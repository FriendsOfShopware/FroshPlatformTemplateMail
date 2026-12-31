<?php

declare(strict_types=1);

namespace Frosh\TemplateMail\Tests\Subscriber;

use Frosh\TemplateMail\DTO\TemplateData;
use Frosh\TemplateMail\DTO\TypeData;
use Frosh\TemplateMail\Services\MailFinderServiceInterface;
use Frosh\TemplateMail\Subscriber\FlowSubscriber;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\Flow\Events\FlowSendMailActionEvent;
use Shopware\Core\Content\MailTemplate\MailTemplateEntity;
use Shopware\Core\Framework\Adapter\Translation\AbstractTranslator;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;

class FlowSubscriberTest extends TestCase
{
    public function testSubscribedEvents(): void
    {
        static::assertSame([
            FlowSendMailActionEvent::class => 'onFlowSendMailActionEvent',
        ], FlowSubscriber::getSubscribedEvents());
    }

    public function testEmptyMailDoesNothing(): void
    {
        $mailTemplateTypeRepository = $this->createMock(EntityRepository::class);
        $mailTemplateTypeRepository->expects(static::never())->method('search');

        $subscriber = new FlowSubscriber(
            $mailTemplateTypeRepository,
            $this->createMock(MailFinderServiceInterface::class),
            $this->createMock(AbstractTranslator::class),
            $this->createMock(EntityRepository::class),
            $this->createMock(SystemConfigService::class),
            $this->createMock(EntityRepository::class),
            $this->createMock(EntityRepository::class),
        );

        $subscriber->onFlowSendMailActionEvent(new FlowSendMailActionEvent(new DataBag([]), new MailTemplateEntity(), new StorableFlow('test', Context::createDefaultContext())));
    }

    public function testTextWithoutFileComesFromTheMailTemplate(): void
    {
        $salesChannelId = Uuid::randomHex();

        $templateData = new TemplateData();
        $templateData->html = new TypeData('html.twig', 'html of this theme');

        $mailTemplate = $this->createMailTemplate('subject of another theme');
        $mailTemplate->addExtension('froshTemplateMail', new ArrayStruct([
            'subject' => 'subject.twig',
            'html' => 'html.twig',
            'plain' => null,
        ]));

        $mailTemplateRepository = $this->createMock(EntityRepository::class);
        $mailTemplateRepository->expects(static::once())
            ->method('search')
            ->with(
                static::anything(),
                static::callback(static fn (Context $context): bool => $context->getSource() instanceof SalesChannelApiSource
                    && $context->getSource()->getSalesChannelId() === $salesChannelId),
            )
            ->willReturn($this->createSearchResult($this->createMailTemplate('subject of the mail template')));

        $dataBag = new DataBag([
            'salesChannelId' => $salesChannelId,
            'subject' => 'subject of another theme',
            'contentHtml' => 'html of another theme',
            'contentPlain' => 'plain of the mail template',
        ]);

        $this->createSubscriber($templateData, $mailTemplateRepository)->onFlowSendMailActionEvent(
            new FlowSendMailActionEvent($dataBag, $mailTemplate, new StorableFlow('test', Context::createDefaultContext())),
        );

        static::assertSame('subject of the mail template', $dataBag->get('subject'));
        static::assertSame('html of this theme', $dataBag->get('contentHtml'));
        static::assertSame('plain of the mail template', $dataBag->get('contentPlain'));
    }

    public function testTextOfAnotherSubscriberIsKept(): void
    {
        $mailTemplate = $this->createMailTemplate('subject of another theme');
        $mailTemplate->addExtension('froshTemplateMail', new ArrayStruct([
            'subject' => 'subject.twig',
            'html' => null,
            'plain' => null,
        ]));

        $mailTemplateRepository = $this->createMock(EntityRepository::class);
        $mailTemplateRepository->expects(static::never())->method('search');

        $dataBag = new DataBag(['salesChannelId' => Uuid::randomHex(), 'subject' => 'subject of a subscriber']);

        $this->createSubscriber(new TemplateData(), $mailTemplateRepository)->onFlowSendMailActionEvent(
            new FlowSendMailActionEvent($dataBag, $mailTemplate, new StorableFlow('test', Context::createDefaultContext())),
        );

        static::assertSame('subject of a subscriber', $dataBag->get('subject'));
    }

    private function createMailTemplate(string $subject): MailTemplateEntity
    {
        $mailTemplate = new MailTemplateEntity();
        $mailTemplate->setId(Uuid::randomHex());
        $mailTemplate->setMailTemplateTypeId(Uuid::randomHex());
        $mailTemplate->setTranslated(['subject' => $subject]);

        return $mailTemplate;
    }

    private function createSubscriber(TemplateData $templateData, EntityRepository $mailTemplateRepository): FlowSubscriber
    {
        $mailTemplateType = $this->createMock(PartialEntity::class);
        $mailTemplateType->method('get')->willReturn('technical-name');

        $mailTemplateTypeRepository = $this->createMock(EntityRepository::class);
        $mailTemplateTypeRepository->method('search')->willReturn($this->createSearchResult($mailTemplateType));

        $languageRepository = $this->createMock(EntityRepository::class);
        $languageRepository->method('search')->willReturn($this->createSearchResult(new LanguageEntity()));

        $mailFinder = $this->createMock(MailFinderServiceInterface::class);
        $mailFinder->method('getTemplateDataByTechnicalName')->willReturn($templateData);

        return new FlowSubscriber(
            $mailTemplateTypeRepository,
            $mailFinder,
            $this->createMock(AbstractTranslator::class),
            $languageRepository,
            $this->createMock(SystemConfigService::class),
            $this->createMock(EntityRepository::class),
            $mailTemplateRepository,
        );
    }

    private function createSearchResult(Entity $entity): EntitySearchResult
    {
        $entities = $this->createMock(EntityCollection::class);
        $entities->method('first')->willReturn($entity);

        $searchResult = $this->createMock(EntitySearchResult::class);
        $searchResult->method('getEntities')->willReturn($entities);

        return $searchResult;
    }
}
