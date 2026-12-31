<?php

declare(strict_types=1);

namespace Frosh\TemplateMail\Services;

use Doctrine\DBAL\Connection;
use Frosh\TemplateMail\DTO\TemplateData;
use Frosh\TemplateMail\DTO\TemplateType;
use Frosh\TemplateMail\DTO\TypeData;
use Frosh\TemplateMail\Services\MailLoader\LoaderInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Twig\Loader\FilesystemLoader;

#[AsAlias]
class MailFinderService implements MailFinderServiceInterface
{
    /**
     * @param LoaderInterface[] $availableLoaders
     */
    public function __construct(
        #[Autowire(service: 'twig.loader.native_filesystem')]
        private readonly FilesystemLoader $filesystemLoader,
        #[AutowireIterator('frosh_template_mail.loader')]
        private readonly iterable $availableLoaders,
        private readonly SearchPathProvider $searchPathProvider,
        private readonly Connection $connection,
    ) {
    }

    public function getTemplateDataByTechnicalName(
        string $technicalName,
        TemplateMailContext $businessEvent,
        ?string $mailTemplateId = null,
    ): TemplateData {
        $templateData = new TemplateData();

        $searchFolders = $this->searchPathProvider->buildPaths($businessEvent);

        foreach ($this->getViewPaths($businessEvent->getSalesChannelId()) as $path) {
            $viewMailFolderPath = $path . '/email';
            if (!\is_dir($viewMailFolderPath)) {
                continue;
            }

            foreach ($this->availableLoaders as $loader) {
                $supportedExtensions = $loader->supportedExtensions();

                foreach ($supportedExtensions as $supportedExtension) {
                    foreach ($searchFolders as $folder) {
                        $folderPath = $viewMailFolderPath . '/' . $folder . '/' . $technicalName;
                        if (!\is_dir($folderPath)) {
                            continue;
                        }

                        $templateData->subject ??= $this->loadTypeData(TemplateType::SUBJECT, $loader, $supportedExtension, $folderPath, $mailTemplateId);
                        $templateData->html ??= $this->loadTypeData(TemplateType::HTML, $loader, $supportedExtension, $folderPath, $mailTemplateId);
                        $templateData->plain ??= $this->loadTypeData(TemplateType::PLAIN, $loader, $supportedExtension, $folderPath, $mailTemplateId);

                        if ($templateData->isAllSet()) {
                            return $templateData;
                        }
                    }
                }
            }
        }

        return $templateData;
    }

    /**
     * The theme of the sales channel, then the themes it inherits from, then everything that is not a theme.
     * Without a theme for the sales channel, all paths are searched.
     *
     * @return array<string>
     */
    private function getViewPaths(string $salesChannelId): array
    {
        /** @var array<string> $paths */
        $paths = $this->filesystemLoader->getPaths();

        /** @var array<string, array{technicalName: string|null, parentId: string|null, assigned: int|string}> $themes */
        $themes = $this->connection->fetchAllAssociativeIndexed(
            'SELECT LOWER(HEX(t.`id`)), t.`technical_name` AS technicalName, LOWER(HEX(t.`parent_theme_id`)) AS parentId, '
            . 'tsc.`sales_channel_id` IS NOT NULL AS assigned FROM `theme` AS t '
            . 'LEFT JOIN `theme_sales_channel` AS tsc ON tsc.`theme_id` = t.`id` AND tsc.`sales_channel_id` = ?',
            [Uuid::fromHexToBytes($salesChannelId)],
        );

        $usedThemes = $this->getUsedThemes($themes);
        if ($usedThemes === []) {
            return $paths;
        }

        $allThemes = \array_filter(\array_column($themes, 'technicalName'));

        return \array_unique([
            ...\array_intersect($this->getNamespacePaths(\array_intersect($usedThemes, $allThemes)), $paths),
            ...\array_diff($paths, $this->getNamespacePaths($allThemes)),
        ]);
    }

    /**
     * @param array<string, array{technicalName: string|null, parentId: string|null, assigned: int|string}> $themes
     *
     * @return array<string>
     */
    private function getUsedThemes(array $themes): array
    {
        $names = [];
        $themeId = \array_key_first(\array_filter($themes, static fn (array $theme) => (bool) $theme['assigned']));

        while ($themeId !== null && isset($themes[$themeId])) {
            // A theme duplicated in the administration has no technical name, its files are those of its parent
            $names[] = $themes[$themeId]['technicalName'];
            $parentId = $themes[$themeId]['parentId'];
            unset($themes[$themeId]);
            $themeId = $parentId;
        }

        $names = \array_values(\array_filter($names));
        if ($names === []) {
            return [];
        }

        // The "views" of the theme.json can name themes that are not a parent in the database
        return \array_unique([...$names, ...$this->getThemesInViews($names[0])]);
    }

    /**
     * @return array<string>
     */
    private function getThemesInViews(string $theme): array
    {
        foreach ($this->getNamespacePaths([$theme]) as $path) {
            $file = \dirname($path) . '/theme.json';
            if (!\is_file($file)) {
                continue;
            }

            $config = \json_decode((string) \file_get_contents($file), true);
            $views = \is_array($config) && \is_array($config['views'] ?? null) ? $config['views'] : [];

            // The last view has the highest priority
            return \array_map(
                static fn (string $view) => \ltrim($view, '@'),
                \array_reverse(\array_filter($views, \is_string(...))),
            );
        }

        return [];
    }

    /**
     * @param array<string> $namespaces
     *
     * @return array<string>
     */
    private function getNamespacePaths(array $namespaces): array
    {
        $paths = [];
        foreach ($namespaces as $namespace) {
            /** @var array<string> $namespacePaths */
            $namespacePaths = $this->filesystemLoader->getPaths($namespace);
            $paths = [...$paths, ...$namespacePaths];
        }

        return $paths;
    }

    private function loadTypeData(
        TemplateType $type,
        LoaderInterface $loader,
        string $supportedExtension,
        string $folderPath,
        ?string $mailTemplateId
    ): ?TypeData {
        $filePath = $folderPath . '/' . $mailTemplateId . '/' . $type->filePart() . $supportedExtension;
        if (\is_file($filePath) && $content = $loader->load($filePath)) {
            return new TypeData(
                $filePath,
                $content,
            );
        }

        $filePath = $folderPath . '/' . $type->filePart() . $supportedExtension;
        if (\is_file($filePath) && $content = $loader->load($filePath)) {
            return new TypeData(
                $filePath,
                $content,
            );
        }

        return null;
    }
}
