<?php

namespace App\Domain\Ai;

use App\Domain\Credentials\ServiceCredentials;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Asks a chat model for one JSON object over the OpenAI-compatible `POST {base}/chat/completions`, which Gemini, OpenAI,
 * OpenRouter, Ollama and others all speak: another provider is another address, key and model, never another class.
 *
 * Not every provider takes a JSON schema. The strictest form it accepts is tried first and remembered; the schema is always in
 * the instructions too. The answer is only ever data: every caller validates each value against what the server knows.
 */
final class AiClient
{
    /** Seconds to wait before asking an overloaded provider (HTTP 503) again. */
    private const RETRY_AFTER = [1, 3];

    /** From strictest to loosest. `+low` asks a reasoning model to think briefly, which not every provider or model accepts. */
    private const FORMATS = ['json_schema+low', 'json_schema', 'json_object+low', 'json_object', 'none'];

    private ?float $deadline = null;

    /**
     * Runs one action (up to a few calls) with a shared time budget. PHP's own limit is wall-clock time under FrankenPHP and
     * belongs to the worker thread, so it is raised for the action and put back.
     *
     * @template T
     *
     * @param  \Closure(self): T  $action
     * @return T
     */
    public function run(\Closure $action): mixed
    {
        $limit = (int) ini_get('max_execution_time');
        $budget = (int) config('ai.budget');
        $this->deadline = microtime(true) + $budget;
        if ($limit > 0) {
            set_time_limit($budget + $limit);
        }

        try {
            return $action($this);
        } finally {
            $this->deadline = null;
            if ($limit > 0) {
                set_time_limit($limit);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $schema  JSON schema of the answer (every property required, no additional ones)
     * @return array<string, mixed>
     *
     * @throws AiException
     */
    public function json(string $instructions, string $input, array $schema): array
    {
        $messages = [
            ['role' => 'system', 'content' => $instructions."\n\nAnswer with one JSON object and nothing else, following this JSON schema:\n".json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
            ['role' => 'user', 'content' => $input],
        ];

        $models = $this->models();
        foreach ($models as $i => $model) {
            $last = $i === array_key_last($models);
            try {
                $response = $this->ask($model, $messages, $schema, $last);
            } catch (ConnectionException $e) {
                Log::warning("AI provider unreachable ({$model}): ".self::redact($e->getMessage()));
                if ($last) {
                    throw AiException::failed('The AI provider could not be reached or took too long to answer. Try again in a moment.');
                }

                continue;
            }

            if ($response->successful()) {
                return self::decode($response->json('choices.0.message.content'));
            }
            $refused = $this->refused($response, $model);
            if ($last || !in_array($response->status(), [404, 429, 500, 503], true)) {
                throw $refused;
            }
        }

        throw AiException::failed('The AI provider gave no answer.');
    }

    /** @return non-empty-list<string> the model from the settings and, at Gemini's own address, the one to turn to when it can't answer */
    private function models(): array
    {
        $model = ServiceCredentials::value(Ai::SERVICE, 'model');
        $backup = (string) config('ai.gemini_backup_model');
        $gemini = parse_url(ServiceCredentials::baseUrl(Ai::SERVICE), PHP_URL_HOST) === 'generativelanguage.googleapis.com';

        return $gemini && $backup !== '' && $backup !== $model ? [$model, $backup] : [$model];
    }

    /** One model's answer, in the strictest form it accepts. Without another model to turn to, an overloaded one is asked again. */
    private function ask(string $model, array $messages, array $schema, bool $last): Response
    {
        $formatKey = 'ai:request:'.md5(ServiceCredentials::baseUrl(Ai::SERVICE).'|'.$model);
        $known = array_search(Cache::get($formatKey), self::FORMATS, true);

        foreach (array_slice(self::FORMATS, $known === false ? 0 : $known) as $format) {
            $response = $this->post($model, $messages, $format, $schema, $last);
            foreach ($last ? self::RETRY_AFTER : [] as $seconds) {
                if ($response->status() !== 503) {
                    break;
                }
                Sleep::for($seconds)->seconds();
                $response = $this->post($model, $messages, $format, $schema, $last);
            }

            // 400/422: maybe only the format is refused, so ask again in a looser one.
            if (!in_array($response->status(), [400, 422], true)) {
                break;
            }
        }
        if ($response->successful()) {
            Cache::put($formatKey, $format, now()->addDay());
        }

        return $response;
    }

    /** @throws ConnectionException */
    private function post(string $model, array $messages, string $format, array $schema, bool $last): Response
    {
        $left = $this->deadline === null ? (int) config('ai.timeout') : (int) floor($this->deadline - microtime(true));
        if ($left < 1) {
            throw AiException::failed('The AI provider took too long to answer.');
        }

        [$format, $effort] = explode('+', $format) + [1 => null];
        $body = ['model' => $model, 'messages' => $messages] + match ($format) {
            'json_schema' => ['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'answer', 'strict' => true, 'schema' => $schema]]],
            'json_object' => ['response_format' => ['type' => 'json_object']],
            default => [],
        } + ($effort === null ? [] : ['reasoning_effort' => $effort]);

        return Http::withToken(ServiceCredentials::value(Ai::SERVICE, 'api_key'))->acceptJson()->withoutRedirecting()
            ->connectTimeout(5)->timeout(min($left, (int) config($last ? 'ai.timeout' : 'ai.timeout_with_backup')))
            ->post(ServiceCredentials::baseUrl(Ai::SERVICE).'/chat/completions', $body);
    }

    /** The provider's own words go to the log only: guests see what kind of problem it is. */
    private function refused(Response $response, string $model): AiException
    {
        Log::warning("AI provider answered HTTP {$response->status()} ({$model}): ".self::redact(Str::limit($response->body(), 400)));

        return AiException::failed(match (true) {
            in_array($response->status(), [401, 403], true) => 'The AI provider rejected the key.',
            $response->status() === 404 => 'The AI provider does not know this model or address.',
            $response->status() === 429 => 'The AI provider is over its rate limit or quota. Try again later.',
            $response->status() === 503 => 'The AI provider is overloaded right now. Try again in a moment.',
            $response->serverError() => 'The AI provider has a problem of its own. Try again later.',
            default => 'The AI provider refused the request (HTTP '.$response->status().'). Check the key and the model in the settings.',
        });
    }

    /** The JSON object of an answer, with or without a code fence or a sentence around it. */
    private static function decode(mixed $text): array
    {
        $text = is_string($text) ? $text : '';
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $data = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;

        return is_array($data) ? $data : throw AiException::failed('The AI provider gave an answer that could not be read. Try again.');
    }

    private static function redact(string $message): string
    {
        $key = ServiceCredentials::value(Ai::SERVICE, 'api_key');

        return $key === '' ? $message : str_replace([$key, rawurlencode($key)], '***', $message);
    }

    /** One line of plain text from an answer, capped. */
    public static function text(mixed $value, int $max): string
    {
        $value = is_string($value) ? preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($value)) : '';

        return Str::limit(trim(preg_replace('/\s+/u', ' ', $value ?? '') ?? ''), $max, '…');
    }
}
