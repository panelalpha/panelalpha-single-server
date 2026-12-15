<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * A fresh screenshot of one page of a project ({@see ScreenshotService::capture()}),
 * read from the Engine's Lighthouse report: the whole page
 * (`fullPageScreenshot`, at the viewport's width) and its first screen
 * (`audits.final-screenshot`, the small image the project thumbnail stores),
 * with what the run says about the page.
 */
final readonly class PageScreenshot
{
    /**
     * @param  list<string>  $warnings  Lighthouse's run warnings
     */
    public function __construct(
        public string $url,
        public ?string $finalUrl,
        public ?int $statusCode,
        public bool $desktop,
        public ?PageImage $fullPage,
        public ?PageImage $firstScreen,
        public ?string $runtimeError = null,
        public array $warnings = [],
    ) {}

    /**
     * @param  array<string, mixed>  $report  a full Lighthouse result (`summary: false`)
     */
    public static function fromReport(string $url, bool $desktop, array $report): self
    {
        $full = Payload::object(Payload::object($report['fullPageScreenshot'] ?? null)['screenshot'] ?? null);
        $audits = Payload::object($report['audits'] ?? null);
        $final = Payload::object(Payload::object($audits['final-screenshot'] ?? null)['details'] ?? null);
        $error = Payload::object($report['runtimeError'] ?? null);

        $warnings = array_values(array_filter(Payload::strings($report['runWarnings'] ?? null), static fn (string $warning): bool => $warning !== ''));

        $finalUrl = Payload::nullableString($report['finalDisplayedUrl'] ?? null) ?? Payload::nullableString($report['finalUrl'] ?? null);

        return new self(
            url: $url,
            finalUrl: $finalUrl,
            statusCode: self::documentStatus($audits, Payload::nullableString($report['mainDocumentUrl'] ?? null) ?? $finalUrl),
            desktop: $desktop,
            fullPage: PageImage::fromDataUri(Payload::nullableString($full['data'] ?? null)),
            firstScreen: PageImage::fromDataUri(Payload::nullableString($final['data'] ?? null)),
            runtimeError: Payload::nullableString($error['message'] ?? null),
            warnings: $warnings,
        );
    }

    /**
     * The HTTP status of the page's document, from the report's network
     * requests: the main document's, else the first document's.
     *
     * @param  array<string, mixed>  $audits
     */
    private static function documentStatus(array $audits, ?string $mainUrl): ?int
    {
        $details = Payload::object(Payload::object($audits['network-requests'] ?? null)['details'] ?? null);
        $first = null;
        foreach (Payload::objects($details['items'] ?? null) as $item) {
            if (($item['resourceType'] ?? null) !== 'Document') {
                continue;
            }
            $status = Payload::int($item['statusCode'] ?? null);
            if ($mainUrl !== null && ($item['url'] ?? null) === $mainUrl) {
                return $status;
            }
            $first ??= $status;
        }

        return $first;
    }
}
