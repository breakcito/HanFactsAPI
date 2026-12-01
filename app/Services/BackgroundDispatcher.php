<?php

namespace App\Services;

use App\Jobs\ProcessDespatchJob;
use App\Jobs\ProcessDocumentJob;
use App\Jobs\SendDespatchToSunatJob;
use App\Jobs\SendDocumentToSunatJob;
use App\Models\Despatch;
use App\Models\Document;
use Illuminate\Support\Facades\Log;

class BackgroundDispatcher
{
    /**
     * Resolve a valid PHP CLI executable (never php-fpm) for spawning background artisan commands.
     */
    public static function resolvePhpCliBinary(): ?string
    {
        if (PHP_SAPI === 'cli' && is_executable(PHP_BINARY)) {
            return PHP_BINARY;
        }

        $candidates = [];

        // e.g. /Users/.../Herd/bin/php84-fpm -> /Users/.../Herd/bin/php84
        if (str_contains(PHP_BINARY, 'fpm')) {
            $candidates[] = preg_replace('/-?fpm$/', '', PHP_BINARY) ?: '';
        }

        $candidates[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php';
        $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';

        $whichPhp = trim((string) @shell_exec('command -v php 2>/dev/null'));
        if ($whichPhp !== '') {
            $candidates[] = $whichPhp;
        }

        foreach (array_unique(array_filter($candidates)) as $candidate) {
            if (is_file($candidate) && is_executable($candidate) && !str_contains(basename($candidate), 'fpm')) {
                return $candidate;
            }
        }

        return null;
    }

    public static function dispatchDocument(Document $document, bool $onlySend = false): void
    {
        if (app()->runningUnitTests() || config('queue.default') !== 'sync') {
            if ($onlySend) {
                SendDocumentToSunatJob::dispatch($document)->onQueue('sunat');
            } else {
                ProcessDocumentJob::dispatch($document)->onQueue('high');
            }

            return;
        }

        $command = $onlySend ? 'haniafacs:send-document' : 'haniafacs:process-document';
        if (!self::spawnArtisanCommand($command, $document->id)) {
            Log::warning("BackgroundDispatcher: fallback a dispatchAfterResponse para {$command} {$document->id}");
            if ($onlySend) {
                SendDocumentToSunatJob::dispatchAfterResponse($document);
            } else {
                ProcessDocumentJob::dispatchAfterResponse($document);
            }
        }
    }

    public static function dispatchDespatch(Despatch $despatch, bool $onlySend = false): void
    {
        if (app()->runningUnitTests() || config('queue.default') !== 'sync') {
            if ($onlySend) {
                SendDespatchToSunatJob::dispatch($despatch)->onQueue('sunat');
            } else {
                ProcessDespatchJob::dispatch($despatch)->onQueue('high');
            }

            return;
        }

        $command = $onlySend ? 'haniafacs:send-despatch' : 'haniafacs:process-despatch';
        if (!self::spawnArtisanCommand($command, $despatch->id)) {
            Log::warning("BackgroundDispatcher: fallback a dispatchAfterResponse para {$command} {$despatch->id}");
            if ($onlySend) {
                SendDespatchToSunatJob::dispatchAfterResponse($despatch);
            } else {
                ProcessDespatchJob::dispatchAfterResponse($despatch);
            }
        }
    }

    private static function spawnArtisanCommand(string $command, string $id): bool
    {
        $phpCli = self::resolvePhpCliBinary();
        if (!$phpCli) {
            return false;
        }

        $logFile = storage_path('logs/background-jobs.log');
        $cmd = sprintf(
            'nohup %s %s %s %s >> %s 2>&1 &',
            escapeshellarg($phpCli),
            escapeshellarg(base_path('artisan')),
            escapeshellarg($command),
            escapeshellarg($id),
            escapeshellarg($logFile)
        );

        exec($cmd, $output, $exitCode);

        return $exitCode === 0;
    }
}
