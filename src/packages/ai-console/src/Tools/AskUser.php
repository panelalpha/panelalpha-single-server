<?php

namespace PanelAlpha\AiConsole\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Tools\Request;

/**
 * `ask_user`: the agent asks the user to choose – the next step, a yes or
 * no, which domain or plan – and the console shows the questions as
 * clickable choices under the answer, one question at a time. The user's
 * picks come back as the next user message.
 *
 * It changes nothing, so it never waits for an approval (a plain laravel/ai
 * tool, not `Approvable`). The turn ends after the step that called it
 * ({@see self::askedIn()}, a `Stop` middleware of the agent): the model
 * cannot answer its own question.
 */
final class AskUser implements Tool
{
    public const string NAME = 'ask_user';

    public const string SHOWN = 'Shown to the user as clickable choices. End your turn now; their answers arrive as the next message.';

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Ask the user to choose: show one or more questions with clickable options (next steps, yes/no, which '
            .'domain, plan or option). Use it instead of listing the options in your answer. Ask separate decisions '
            .'as separate questions (up to 5). The user answers with a click; their answers arrive as the next message, '
            .'so end your turn after calling it.';
    }

    public function schema(JsonSchema $schema): array
    {
        $option = $schema->object([
            'label' => $schema->string()->max(60)->description('The chip text, short (at most 60 characters).')->required(),
            'value' => $schema->string()->description('The text sent to you when the user picks it. Omit to send the label.'),
            'description' => $schema->string()->description('A short explanation shown with the option.'),
        ]);
        $question = $schema->object([
            'question' => $schema->string()->description('The question, one sentence.')->required(),
            'options' => $schema->array()->items($option)->min(2)->max(8)->description('2 to 8 options.')->required(),
            'multi_select' => $schema->boolean()->description('The user may pick several options (default false).'),
            'allow_other' => $schema->boolean()->description('The user may type their own answer instead (default true).'),
        ]);

        return [
            'questions' => $schema->array()->items($question)->min(1)->max(5)->description('1 to 5 questions, asked one after another.')->required(),
        ];
    }

    public function handle(Request $request): string
    {
        $validator = Validator::make($request->all(), [
            'questions' => ['required', 'array', 'min:1', 'max:5'],
            'questions.*' => ['required', 'array'],
            'questions.*.question' => ['required', 'string', 'max:500'],
            'questions.*.options' => ['required', 'array', 'min:2', 'max:8'],
            'questions.*.options.*' => ['required', 'array'],
            'questions.*.options.*.label' => ['required', 'string', 'max:60'],
            'questions.*.options.*.value' => ['nullable', 'string', 'max:1000'],
            'questions.*.options.*.description' => ['nullable', 'string', 'max:300'],
            'questions.*.multi_select' => ['nullable', 'boolean'],
            'questions.*.allow_other' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return (string) json_encode([
                'error' => 'The questions were not shown: '.$validator->errors()->first().' Fix them and call ask_user again.',
                'errors' => $validator->errors()->toArray(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return self::SHOWN;
    }

    /**
     * Whether the step before this one showed the user questions (an
     * `ask_user` call that was not refused): the run stops there. A refused
     * call (bad questions) goes back to the model to fix.
     */
    public static function askedIn(PendingStep $step): bool
    {
        $last = $step->steps === [] ? null : $step->steps[array_key_last($step->steps)];
        if ($last === null) {
            return false;
        }
        foreach ($last->toolResults as $result) {
            if ($result->name === self::NAME && $result->result === self::SHOWN) {
                return true;
            }
        }

        return false;
    }
}
