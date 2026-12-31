<?php

declare(strict_types=1);

namespace Frosh\TemplateMail\Subscriber;

use Frosh\TemplateMail\DTO\TemplateData;
use Frosh\TemplateMail\Services\MailFinderServiceInterface;
use Frosh\TemplateMail\Services\TemplateMailContext;
use Shopware\Core\Content\Flow\Events\FlowSendMailActionEvent;
use Shopware\Core\Content\MailTemplate\Aggregate\MailTemplateType\MailTemplateTypeCollection;
use Shopware\Core\Content\MailTemplate\MailTemplateCollection;
use Shopware\Core\Content\MailTemplate\MailTemplateEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Translation\AbstractTranslator;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\ParameterBag;

class FlowSubscriber implements EventSubscriberInterface
{
    /**
     * @param EntityRepository<MailTemplateTypeCollection> $mailTemplateTypeRepository
     * @param EntityRepository<LanguageCollection> $languageRepository
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     * @param EntityRepository<MailTemplateCollection> $mailTemplateRepository
     */
    public function __construct(
        private readonly EntityRepository $mailTemplateTypeRepository,
        private readonly MailFinderServiceInterface $mailFinderService,
        #[Autowire(service: Translator::class)]
        private readonly AbstractTranslator $translator,
        private readonly EntityRepository $languageRepository,
        private readonly SystemConfigService $systemConfigService,
        private readonly EntityRepository $salesChannelRepository,
        private readonly EntityRepository $mailTemplateRepository,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            FlowSendMailActionEvent::class => 'onFlowSendMailActionEvent',
        ];
    }

    public function onFlowSendMailActionEvent(FlowSendMailActionEvent $event): void
    {
        $mailTemplateTypeId = $event->getMailTemplate()->getMailTemplateTypeId();
        if ($mailTemplateTypeId === null) {
            return;
        }

        $this->sendMail($event->getDataBag(), $mailTemplateTypeId, $event->getContext(), $event->getMailTemplate());
    }

    private function sendMail(DataBag $dataBag, string $mailTemplateTypeId, Context $context, MailTemplateEntity $mailTemplate): void
    {
        $templateId = $dataBag->get('templateId', null);
        \assert($templateId === null || \is_string($templateId));

        $event = $this->createTemplateMailContext($dataBag, $context);

        $this->fixTranslator($event);

        $technicalName = $this->getTechnicalName($mailTemplateTypeId, $context);
        $templateData = $this->mailFinderService->getTemplateDataByTechnicalName($technicalName, $event, $templateId);

        $this->restoreTextsWithoutFile($dataBag, $templateData, $mailTemplate, $context);

        if ($templateData->html !== null) {
            $dataBag->set('contentHtml', $templateData->html->content);
        }

        if ($templateData->plain !== null) {
            $dataBag->set('contentPlain', $templateData->plain->content);
        }

        if ($templateData->subject !== null) {
            $subject = $templateData->subject->content;
            $salesChannelId = $dataBag->get('salesChannelId') ?: null;

            if (\is_string($salesChannelId)) {
                $debugMode = $this->systemConfigService->getBool('FroshPlatformTemplateMail.config.debugMode', $salesChannelId);
                if ($debugMode) {
                    $subject = \sprintf(
                        'DEBUG: %s (%s - %s - %s)',
                        $subject,
                        $this->getSalesChannelName($salesChannelId, $context),
                        $this->getLocaleCode($context->getLanguageId(), $context),
                        $technicalName,
                    );
                }
            }
            $dataBag->set('subject', $subject);
        }
    }

    /**
     * Outside of a sales channel the mail template is loaded with the files of any theme. A text that the theme of
     * this sales channel has no file for must come from the mail template itself.
     */
    private function restoreTextsWithoutFile(DataBag $dataBag, TemplateData $templateData, MailTemplateEntity $mailTemplate, Context $context): void
    {
        $salesChannelId = $dataBag->get('salesChannelId');
        $loadedFiles = $mailTemplate->getExtension('froshTemplateMail');
        if (!\is_string($salesChannelId) || !$loadedFiles instanceof ArrayStruct) {
            return;
        }

        $files = [
            'subject' => [$loadedFiles->get('subject'), $templateData->subject],
            'contentHtml' => [$loadedFiles->get('html'), $templateData->html],
            'contentPlain' => [$loadedFiles->get('plain'), $templateData->plain],
        ];

        $fields = [];
        foreach ($files as $field => [$loadedFile, $file]) {
            // Keep a text that another subscriber has set
            if ($loadedFile !== null && $file === null && $dataBag->get($field) === $mailTemplate->getTranslation($field)) {
                $fields[] = $field;
            }
        }

        if ($fields === []) {
            return;
        }

        $salesChannelContext = new Context(
            new SalesChannelApiSource($salesChannelId),
            $context->getRuleIds(),
            $context->getCurrencyId(),
            $context->getLanguageIdChain(),
            $context->getVersionId(),
            $context->getCurrencyFactor(),
            $context->considerInheritance(),
            $context->getTaxState(),
            $context->getRounding(),
        );

        $reloaded = $this->mailTemplateRepository
            ->search(new Criteria([$mailTemplate->getId()]), $salesChannelContext)
            ->getEntities()
            ->first();

        if ($reloaded === null) {
            return;
        }

        foreach ($fields as $field) {
            $dataBag->set($field, $reloaded->getTranslation($field));
        }
    }

    private function createTemplateMailContext(ParameterBag $dataBag, Context $context): TemplateMailContext
    {
        $salesChannelId = $dataBag->get('salesChannelId');
        $languageId = $dataBag->get('languageId');

        return new TemplateMailContext(
            \is_string($salesChannelId) ? $salesChannelId : Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            $context,
            \is_string($languageId) ? $languageId : null,
        );
    }

    private function fixTranslator(TemplateMailContext $businessEvent): void
    {
        $languageId = $businessEvent->getLanguageId() ?? $businessEvent->getContext()->getLanguageId();
        $localCode = $this->getLocaleCode(
            $languageId,
            $businessEvent->getContext(),
        );

        if ($localCode === null) {
            return;
        }

        $this->translator->resetInjection();

        $this->translator->injectSettings(
            $businessEvent->getSalesChannelId(),
            $languageId,
            $localCode,
            $businessEvent->getContext(),
        );
    }

    private function getLocaleCode(string $languageId, Context $context): ?string
    {
        $criteria = new Criteria([$languageId]);
        $criteria->addAssociation('locale');

        /** @var LanguageEntity $language */
        $language = $this->languageRepository->search($criteria, $context)->getEntities()->first();

        return $language->getLocale()?->getCode();
    }

    private function getSalesChannelName(string $salesChannelId, Context $context): string
    {
        $criteria = new Criteria([$salesChannelId]);

        /** @var SalesChannelEntity $salesChannel */
        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->first();

        /** @var string */
        $name = $salesChannel->getTranslation('name');

        return $name;
    }

    private function getTechnicalName(string $mailTemplateTypeId, Context $context): string
    {
        $criteria = new Criteria([$mailTemplateTypeId]);
        $criteria->addFields(['technicalName']);

        /** @var PartialEntity|null $mailTemplateType */
        $mailTemplateType = $this->mailTemplateTypeRepository->search($criteria, $context)->getEntities()->first();

        $technicalName = $mailTemplateType?->get('technicalName');

        if (!\is_string($technicalName)) {
            throw new \RuntimeException('technicalName could not be determined');
        }

        return $technicalName;
    }
}
