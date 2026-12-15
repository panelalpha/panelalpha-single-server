<?php

namespace Tests\Unit\ClientArea\Projects;

use PanelAlpha\ClientArea\Projects\PageImage;
use PanelAlpha\ClientArea\Projects\PageScreenshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The images of a Lighthouse report (`PageImage::fromDataUri`) and the page
 * facts `PageScreenshot::fromReport` reads beside them.
 */
final class PageImageTest extends TestCase
{
    /** A 1×1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    public function test_an_image_data_uri_is_split_into_its_type_and_data_with_its_size(): void
    {
        $image = PageImage::fromDataUri('data:IMAGE/PNG;base64,'.self::PNG);

        $this->assertNotNull($image);
        $this->assertSame(['image/png', self::PNG, 1, 1], [$image->mimeType, $image->base64, $image->width, $image->height]);
    }

    public function test_an_image_php_cannot_measure_has_no_size(): void
    {
        $image = PageImage::fromDataUri('data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0not-a-whole-jpeg"));

        $this->assertNotNull($image);
        $this->assertSame('image/jpeg', $image->mimeType);
        $this->assertNull($image->width);
        $this->assertNull($image->height);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function notImages(): array
    {
        return [
            'nothing' => [null],
            'no comma' => ['data:image/png;base64'],
            'not a data URI' => ['https://example.com/a.png,'.self::PNG],
            'not an image' => ['data:text/html;base64,'.base64_encode('<p>')],
            'not base64' => ['data:image/png,'.self::PNG],
            'bad base64' => ['data:image/png;base64,***'],
            'empty' => ['data:image/png;base64,'],
        ];
    }

    #[DataProvider('notImages')]
    public function test_anything_else_is_no_image(?string $uri): void
    {
        $this->assertNull(PageImage::fromDataUri($uri));
    }

    public function test_the_document_status_is_the_main_documents_else_the_first_documents(): void
    {
        $items = [
            ['url' => 'https://site.example.com/', 'resourceType' => 'Document', 'statusCode' => 301],
            ['url' => 'https://site.example.com/app.js', 'resourceType' => 'Script', 'statusCode' => 500],
            ['url' => 'https://site.example.com/home', 'resourceType' => 'Document', 'statusCode' => 200],
        ];
        $report = [
            'finalUrl' => 'https://site.example.com/home',
            'mainDocumentUrl' => 'https://site.example.com/home',
            'audits' => ['network-requests' => ['details' => ['items' => $items]]],
        ];

        $main = PageScreenshot::fromReport('https://site.example.com/', true, $report);
        $this->assertSame(200, $main->statusCode);
        $this->assertSame('https://site.example.com/home', $main->finalUrl);
        $this->assertNull($main->fullPage);
        $this->assertNull($main->firstScreen);

        unset($report['mainDocumentUrl']);
        $report['finalUrl'] = 'https://site.example.com/elsewhere';
        $this->assertSame(301, PageScreenshot::fromReport('https://site.example.com/', true, $report)->statusCode);

        $this->assertNull(PageScreenshot::fromReport('https://site.example.com/', false, [])->statusCode);
    }
}
