<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Monolog\Level;
use Monolog\LogRecord;
use Rozkalns\TelegramAlerts\TelegramClient;
use Rozkalns\TelegramAlerts\TelegramHandler;

beforeEach(function (): void {
    Http::fake();
    Cache::flush();
});

function makeLogRecord(string $message = 'Test error', array $context = []): LogRecord
{
    return new LogRecord(
        datetime: new DateTimeImmutable,
        channel: 'test',
        level: Level::Error,
        message: $message,
        context: $context,
    );
}

it('sends an error log message to telegram', function (): void {
    $client = app(TelegramClient::class);
    $handler = new TelegramHandler($client);

    $handler->handle(makeLogRecord('Something went wrong'));

    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'Something went wrong')
        && str_contains((string) $request['text'], 'TestApp')
        && str_contains((string) $request['text'], 'Error'));
});

it('rate limits duplicate messages', function (): void {
    $client = app(TelegramClient::class);
    $handler = new TelegramHandler($client);

    $handler->handle(makeLogRecord('Duplicate error'));
    $handler->handle(makeLogRecord('Duplicate error'));

    Http::assertSentCount(1);
});

it('allows different messages through', function (): void {
    $client = app(TelegramClient::class);
    $handler = new TelegramHandler($client);

    $handler->handle(makeLogRecord('Error one'));
    $handler->handle(makeLogRecord('Error two'));

    Http::assertSentCount(2);
});

it('truncates long messages', function (): void {
    $client = app(TelegramClient::class);
    $handler = new TelegramHandler($client);

    $handler->handle(makeLogRecord(str_repeat('x', 4000)));

    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], '<code>'.str_repeat('x', 3000).'… (truncated)</code>'));
});

it('includes exception file and line when context has exception', function (): void {
    $client = app(TelegramClient::class);
    $handler = new TelegramHandler($client);

    app()->setBasePath(dirname(__DIR__));
    $exception = new RuntimeException('Boom');
    $handler->handle(makeLogRecord('Error with exception', ['exception' => $exception]));

    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'RuntimeException')
        && str_contains((string) $request['text'], '📄 <code>tests/TelegramHandlerTest.php:'.$exception->getLine().'</code>'));
});

it('is a no-op when client is not configured', function (): void {
    $client = new TelegramClient(token: '', chatId: '');
    $handler = new TelegramHandler($client);

    $handler->handle(makeLogRecord('Should not send'));

    Http::assertNothingSent();
});

it('includes app url and environment in the message', function (): void {
    $client = app(TelegramClient::class);
    $handler = new TelegramHandler($client);

    $handler->handle(makeLogRecord('Test'));

    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'https://test.example.com')
        && str_contains((string) $request['text'], 'testing'));
});

it('names the user by ID and the livewire component without its page path', function (): void {
    $handler = new TelegramHandler(app(TelegramClient::class));

    $handler->handle(makeLogRecord('Boom', [
        'userId' => 42,
        'livewire_components' => ['pages::orders.edit @ /o/secret-token/edit', 'pages::orders.edit @ /o/other-token/edit'],
    ]));

    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], "<code>Boom</code>\n\n👤 #42\n🧩 <code>pages::orders.edit</code>\n\n📍")
        && ! str_contains((string) $request['text'], 'token'));
});

it('shows a string user ID', function (): void {
    $handler = new TelegramHandler(app(TelegramClient::class));

    $handler->handle(makeLogRecord('Boom', ['userId' => '01JABC']));

    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], '👤 #01JABC'));
});

it('leaves the user and component lines out when the context has none', function (array $context): void {
    $handler = new TelegramHandler(app(TelegramClient::class));

    $handler->handle(makeLogRecord('Boom', $context));

    Http::assertSent(fn ($request): bool => ! str_contains((string) $request['text'], '👤')
        && ! str_contains((string) $request['text'], '🧩'));
})->with([
    'no context' => [[]],
    'empty values' => [['userId' => '', 'livewire_components' => []]],
    'unexpected types' => [['userId' => ['x'], 'livewire_components' => 'x']],
]);

it('ignores records below its configured level', function (): void {
    $handler = new TelegramHandler(app(TelegramClient::class), Level::Critical);

    $handler->handle(makeLogRecord('Only an error'));

    Http::assertNothingSent();
});
