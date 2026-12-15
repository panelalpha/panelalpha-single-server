<?php

namespace PanelAlpha\Community\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PanelAlpha\ClientArea\Contracts\PanelLanguages;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Settings\PanelAddressMove;
use PanelAlpha\ClientArea\Support\DateFormats;
use PanelAlpha\Hub\HubPairing;
use PanelAlpha\Community\Http\Requests\SettingsRequest;
use PanelAlpha\Community\Http\Requests\SettingsUrlRequest;
use PanelAlpha\Community\Settings\SitesBaseDomain;

/**
 * Read and write of the three basic panel settings for the signed-in owner,
 * the panel's URL and the Engine's sites base domain.
 */
class SettingsController extends Controller
{
    private const string DEFAULT_NAME = 'My Server';

    private const string DEFAULT_LANGUAGE = 'en';

    public function show(PanelSettings $settings, PanelLanguages $languages, PanelUrl $panelUrl): JsonResponse
    {
        return response()->json($this->payload($settings, $languages, $panelUrl));
    }

    public function update(
        SettingsRequest $request,
        PanelSettings $settings,
        PanelLanguages $languages,
        PanelUrl $panelUrl,
        SitesBaseDomain $sitesBaseDomain,
    ): JsonResponse {
        /** @var array{name: string, default_language: string, default_date_format: string, sites_base_domain?: ?string} $data */
        $data = $request->validated();

        // The whole General form in one request: a default domain sent here is saved like the dedicated route's, and
        // its refusal is the field error before anything else is stored.
        if (array_key_exists('sites_base_domain', $data)) {
            $sitesBaseDomain->save($data['sites_base_domain']);
        }

        DB::transaction(function () use ($settings, $data): void {
            $settings->set('userapp.name', $data['name']);
            $settings->set('userapp.default-language', $data['default_language']);
            $settings->set('userapp.default-date-format', $data['default_date_format']);
        });

        return response()->json($this->payload($settings, $languages, $panelUrl));
    }

    /**
     * Save the panel's public URL. The panel is moved there on the Engine first,
     * so a refusal leaves the stored URL and the address as they were;
     * `moved` says the old address no longer answers, so the browser goes to the
     * new one.
     */
    public function updateUrl(
        SettingsUrlRequest $request,
        PanelSettings $settings,
        PanelAddressMove $address,
        HubPairing $hub,
    ): JsonResponse {
        /** @var array{url: string} $data */
        $data = $request->validated();
        $origin = SettingsUrlRequest::originOf($data['url']);

        $moved = $address->move(SettingsUrlRequest::hostOf($data['url']), SettingsUrlRequest::portOf($data['url']));

        DB::transaction(function () use ($settings, $hub, $origin): void {
            $settings->set('userapp.url', $origin);
            $hub->updateAdminUrl($origin);
        });

        // The Hub sends a Hub login to the reported address: tell it now, not at the next 5-minute report.
        if ($hub->isPaired()) {
            dispatch(static fn () => Artisan::call('hub:report'))->afterResponse();
        }

        // A move whose certificate the authority refused for now says so (PanelAddressMove::CERTIFICATE_PENDING).
        $warning = $address->warning();

        return response()->json(['url' => $origin, 'moved' => $moved, ...($warning === null ? [] : ['warning' => $warning])]);
    }

    /**
     * Its own request, as it asks the Engine: an outage leaves the other
     * settings loading.
     */
    public function sitesBaseDomain(SitesBaseDomain $sitesBaseDomain): JsonResponse
    {
        return response()->json($sitesBaseDomain->describe());
    }

    /**
     * Projects that exist keep their domain. Answers what GET answers, read
     * after the change.
     */
    public function updateSitesBaseDomain(Request $request, SitesBaseDomain $sitesBaseDomain): JsonResponse
    {
        $data = $request->validate([
            'sites_base_domain' => ['present', 'nullable', 'string', 'max:253'],
        ]);

        $sitesBaseDomain->save($data['sites_base_domain'] ?? null);

        return response()->json($sitesBaseDomain->describe());
    }

    /**
     * The values agree with `/home`: a stored empty string falls back too.
     *
     * @return array{name: string, default_language: string, default_date_format: string, languages: list<string>, date_formats: list<string>, url: string}
     */
    private function payload(PanelSettings $settings, PanelLanguages $languages, PanelUrl $panelUrl): array
    {
        return [
            'name' => self::nonEmpty($settings->get('userapp.name'), self::DEFAULT_NAME),
            'default_language' => self::nonEmpty($settings->get('userapp.default-language'), self::DEFAULT_LANGUAGE),
            'default_date_format' => DateFormats::normalize($settings->get('userapp.default-date-format')),
            'languages' => $languages->codes(),
            'date_formats' => DateFormats::ALL,
            'url' => $panelUrl->base(),
        ];
    }

    private static function nonEmpty(?string $value, string $default): string
    {
        return $value !== null && $value !== '' ? $value : $default;
    }
}
