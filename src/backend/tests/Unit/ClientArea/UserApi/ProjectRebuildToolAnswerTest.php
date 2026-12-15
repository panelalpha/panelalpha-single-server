<?php

namespace Tests\Unit\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\ProjectRebuildTool;
use PHPUnit\Framework\TestCase;

/**
 * `project_rebuild` (REST `POST /projects/{id}/redeploy`) answers 202 with
 * `deploy_log_id: null`: the Engine names the deploy only when its queued task
 * starts. The description says what the answer holds and where the deploy
 * shows up.
 */
final class ProjectRebuildToolAnswerTest extends TestCase
{
    public function test_the_description_says_the_answer_has_no_deploy_log_id_and_where_the_deploy_appears(): void
    {
        $description = (string) ProjectRebuildTool::definition()['description'];

        $this->assertStringNotContainsString('answers the deploy log id', $description);
        $this->assertStringContainsString('`deploy_log_id` is null', $description);
        $this->assertStringContainsString('deploy_list', $description);
    }
}
