<?php

namespace PanelAlpha\ClientArea\Console;

use Illuminate\Console\Command;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiDocument;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes the OpenAPI 3 document of the REST API for the website
 * ({@see UserApiDocument::export()}): every operation the plan offers to
 * keys, with no caller and no Engine. Each edition's image
 * writes its own: Community's has its server's operations, a paid plan's the
 * ones its packages bring, and only a plan with resellers the Reseller Area.
 */
final class OpenApiExportCommand extends Command
{
    public const string NAME = 'api:openapi';

    protected $signature = self::NAME.'
        {--plan= : The plan to describe (community, single-server-pro, single-server-business, multi-server-business); the panel\'s own when omitted}
        {--output= : The file to write; the standard output when omitted}';

    protected $description = 'Write the OpenAPI document of the REST API this panel offers to keys';

    public function handle(UserApiDocument $document, PlanFeatures $plans): int
    {
        $running = $plans->plan();
        $plan = Payload::nullableString($this->option('plan')) ?? $running;
        if (! array_key_exists($plan, PlanFeature::TABLE)) {
            $this->error("Unknown plan {$plan}: one of ".implode(', ', array_keys(PlanFeature::TABLE)).'.');

            return self::FAILURE;
        }
        // The Community panel has no paid package, a paid one no Community package: neither can describe the other.
        if (($plan === PlanFeatures::COMMUNITY) !== ($running === PlanFeatures::COMMUNITY)) {
            $this->error("This panel cannot describe the {$plan} plan: export it from that edition's image.");

            return self::FAILURE;
        }

        $json = $document->export($plan);
        $file = Payload::nullableString($this->option('output'));
        if ($file === null) {
            $this->output->write($json, false, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }
        if (@file_put_contents($file, $json) !== strlen($json)) {
            $this->error("{$file} could not be written.");

            return self::FAILURE;
        }
        $this->line("The {$plan} document is in {$file}.");

        return self::SUCCESS;
    }
}
