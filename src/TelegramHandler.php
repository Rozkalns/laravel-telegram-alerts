<?php

declare(strict_types=1);

namespace Rozkalns\TelegramAlerts;

use Illuminate\Support\Str;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

final class TelegramHandler extends AbstractProcessingHandler
{
    public function __construct(
        private readonly TelegramClient $client,
        int|string|Level $level = Level::Error,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        if (! $this->client->isConfigured()) {
            return;
        }

        $cacheKey = 'telegram_log_'.md5($record->message);
        if (cache()->has($cacheKey)) {
            return;
        }

        cache()->put($cacheKey, true, 60);

        $message = $record->message;
        if (mb_strlen($message) > 3000) {
            $message = mb_substr($message, 0, 3000).'… (truncated)';
        }

        $lines = [sprintf('<code>%s</code>', e($message))];

        $exception = $record->context['exception'] ?? null;
        if ($exception instanceof Throwable) {
            $file = str_replace(base_path().'/', '', $exception->getFile());
            $lines[] = '';
            $lines[] = sprintf('📄 <code>%s:%d</code>', e($file), $exception->getLine());
            $lines[] = sprintf('💥 <code>%s</code>', e($exception::class));
        }

        $source = [...self::user($record->context), ...self::components($record->context)];

        if ($source !== []) {
            $lines = [...$lines, '', ...$source];
        }

        $this->client->send(
            TelegramMessage::make('🚨', e($record->level->name))->lines($lines)->at($record->datetime),
        );
    }

    /**
     * @param  array<array-key, mixed>  $context
     * @return list<string>
     */
    private static function user(array $context): array
    {
        $id = $context['userId'] ?? null;

        return is_int($id) || (is_string($id) && $id !== '') ? [sprintf('👤 #%s', e((string) $id))] : [];
    }

    /**
     * @param  array<array-key, mixed>  $context
     * @return list<string>
     */
    private static function components(array $context): array
    {
        $components = $context['livewire_components'] ?? null;

        if (! is_array($components)) {
            return [];
        }

        $names = array_map(
            fn (string $component): string => Str::before($component, ' @ '),
            array_filter($components, is_string(...)),
        );

        return array_map(
            fn (string $name): string => sprintf('🧩 <code>%s</code>', e($name)),
            array_values(array_unique($names)),
        );
    }
}
