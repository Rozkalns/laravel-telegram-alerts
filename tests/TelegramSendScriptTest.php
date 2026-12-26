<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * @param  array<string, string>  $env
 */
function runTelegramSend(string $dir, int $status, array $env = []): ProcessResult
{
    File::put($dir.'/curl', <<<'BASH'
        #!/usr/bin/env bash
        cat > "$FAKE_DIR/stdin"
        printf '%s\n' "$@" > "$FAKE_DIR/args"
        while [ $# -gt 0 ]; do [ "$1" = -o ] && printf '{"description":"Bad Request"}' > "$2"; shift; done
        printf '%s' "$FAKE_STATUS"
        BASH);
    File::chmod($dir.'/curl', 0755);

    return Process::env([
        'PATH' => $dir.':'.getenv('PATH'),
        'FAKE_DIR' => $dir,
        'FAKE_STATUS' => (string) $status,
        'TELEGRAM_BOT_TOKEN' => 'test-token',
        'TELEGRAM_CHAT_ID' => '42',
        ...$env,
    ])->run([__DIR__.'/../bin/telegram-send', $dir.'/message.html']);
}

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/telegram-send-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->dir);
    File::put($this->dir.'/message.html', '<b>Hello</b>');
});

afterEach(function (): void {
    File::deleteDirectory($this->dir);
});

it('sends the file and keeps the token out of the process list', function (): void {
    $result = runTelegramSend($this->dir, 200);

    expect($result->exitCode())->toBe(0)
        ->and(trim($result->output()))->toBe('200')
        ->and(trim(File::get($this->dir.'/stdin')))->toBe('url = "https://api.telegram.org/bottest-token/sendMessage"')
        ->and(File::get($this->dir.'/args'))
        ->toContain('chat_id=42', 'parse_mode=HTML', 'text@'.$this->dir.'/message.html')
        ->not->toContain('test-token');
});

it('fails and shows the answer when Telegram refuses the message', function (): void {
    $result = runTelegramSend($this->dir, 400);

    expect($result->exitCode())->toBe(1)
        ->and(trim($result->output()))->toBe('400')
        ->and($result->errorOutput())->toContain('Bad Request');
});

it('does not call Telegram without a message or credentials', function (string $message, array $env): void {
    File::put($this->dir.'/message.html', $message);

    expect(runTelegramSend($this->dir, 200, $env)->exitCode())->not->toBe(0)
        ->and(File::exists($this->dir.'/stdin'))->toBeFalse();
})->with([
    'empty message' => ['', []],
    'no token' => ['Hello', ['TELEGRAM_BOT_TOKEN' => '']],
    'no chat id' => ['Hello', ['TELEGRAM_CHAT_ID' => '']],
]);
