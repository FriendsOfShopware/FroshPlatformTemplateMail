<?php

declare(strict_types=1);

namespace Frosh\TemplateMail\Tests\Services;

use Doctrine\DBAL\Connection;
use Frosh\TemplateMail\DTO\TemplateData;
use Frosh\TemplateMail\Services\MailFinderService;
use Frosh\TemplateMail\Services\MailLoader\TwigLoader;
use Frosh\TemplateMail\Services\SearchPathProvider;
use Frosh\TemplateMail\Services\TemplateMailContext;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Loader\FilesystemLoader;

class MailFinderServiceTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/frosh-template-mail-' . Uuid::randomHex();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testThemeOfAnotherSalesChannelIsNotSearched(): void
    {
        $this->addFile('OtherTheme', 'subject');
        $this->addFile('MyTheme', 'html');

        $data = $this->find(['OtherTheme', 'MyTheme'], [
            'other' => $this->theme('OtherTheme'),
            'mine' => $this->theme('MyTheme', assigned: true),
        ]);

        static::assertNull($data->subject);
        static::assertSame('MyTheme html', $data->html?->content);
    }

    public function testThemeWithASimilarNameIsNotSearched(): void
    {
        $this->addFile('MyThemeFoo', 'subject');
        $this->addFile('MyTheme', 'subject');

        $data = $this->find(['MyThemeFoo', 'MyTheme'], [
            'foo' => $this->theme('MyThemeFoo'),
            'mine' => $this->theme('MyTheme', assigned: true),
        ]);

        static::assertSame('MyTheme subject', $data->subject?->content);
    }

    public function testThemeComesBeforeItsParentAndThenPlugins(): void
    {
        $this->addFile('Plugin', 'subject');
        $this->addFile('Plugin', 'html');
        $this->addFile('Plugin', 'plain');
        $this->addFile('ParentTheme', 'subject');
        $this->addFile('ParentTheme', 'html');
        $this->addFile('MyTheme', 'subject');

        $data = $this->find(['Plugin', 'ParentTheme', 'MyTheme'], [
            'parent' => $this->theme('ParentTheme'),
            'mine' => $this->theme('MyTheme', 'parent', true),
        ]);

        static::assertSame('MyTheme subject', $data->subject?->content);
        static::assertSame('ParentTheme html', $data->html?->content);
        static::assertSame('Plugin plain', $data->plain?->content);
    }

    public function testDuplicatedThemeUsesTheFilesOfItsParent(): void
    {
        $this->addFile('OtherTheme', 'subject');
        $this->addFile('MyTheme', 'subject');

        $data = $this->find(['OtherTheme', 'MyTheme'], [
            'other' => $this->theme('OtherTheme'),
            'mine' => $this->theme('MyTheme'),
            'copy' => $this->theme(null, 'mine', true),
        ]);

        static::assertSame('MyTheme subject', $data->subject?->content);
    }

    public function testThemeNamedInTheViewsIsSearched(): void
    {
        $this->addFile('OtherTheme', 'subject');
        $this->addFile('BaseTheme', 'subject');

        (new Filesystem())->dumpFile(
            $this->directory . '/MyTheme/theme.json',
            '{"views": ["@Storefront", "@Plugins", "@BaseTheme", "@MyTheme"]}',
        );

        $data = $this->find(['OtherTheme', 'BaseTheme', 'MyTheme'], [
            'other' => $this->theme('OtherTheme'),
            'base' => $this->theme('BaseTheme'),
            'mine' => $this->theme('MyTheme', assigned: true),
        ]);

        static::assertSame('BaseTheme subject', $data->subject?->content);
    }

    public function testAllPathsAreSearchedWithoutATheme(): void
    {
        $this->addFile('OtherTheme', 'subject');

        $data = $this->find(['OtherTheme'], ['other' => $this->theme('OtherTheme')]);

        static::assertSame('OtherTheme subject', $data->subject?->content);
    }

    private function addFile(string $bundle, string $type): void
    {
        (new Filesystem())->dumpFile(
            $this->directory . '/' . $bundle . '/views/email/global/test/' . $type . '.twig',
            $bundle . ' ' . $type,
        );
    }

    /**
     * @return array{technicalName: string|null, parentId: string|null, assigned: int}
     */
    private function theme(?string $technicalName, ?string $parentId = null, bool $assigned = false): array
    {
        return ['technicalName' => $technicalName, 'parentId' => $parentId, 'assigned' => (int) $assigned];
    }

    /**
     * @param array<string> $bundles
     * @param array<string, array{technicalName: string|null, parentId: string|null, assigned: int}> $themes
     */
    private function find(array $bundles, array $themes): TemplateData
    {
        $filesystemLoader = new FilesystemLoader();
        foreach ($bundles as $bundle) {
            $path = $this->directory . '/' . $bundle . '/views';
            (new Filesystem())->mkdir($path);
            $filesystemLoader->addPath($path);
            $filesystemLoader->addPath($path, $bundle);
        }

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociativeIndexed')->willReturn($themes);

        $searchPathProvider = $this->createMock(SearchPathProvider::class);
        $searchPathProvider->method('buildPaths')->willReturn(['global']);

        $service = new MailFinderService($filesystemLoader, [new TwigLoader()], $searchPathProvider, $connection);

        return $service->getTemplateDataByTechnicalName(
            'test',
            new TemplateMailContext(Uuid::randomHex(), Context::createDefaultContext()),
        );
    }
}
