<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\File;
use JsonSerializable;
use Throwable;

class InternLogService
{
    private const MAX_STRING_LENGTH = 4000;

    /**
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        'password',
        'sol_pass',
        'client_secret',
        'certificate_password',
        'certificate_pass',
        'token',
        'access_token',
        'authorization',
        'x-api-key',
        'secret',
        'webhook_secret',
        'mail_password',
        'api_key',
    ];

    /**
     * Record a structured JSONL entry into storage/logs/intern/intern-YYYY-MM-DD.jsonl.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function log(array $entry): void
    {
        try {
            $now = Carbon::now('America/Lima');
            $dir = self::baseDir();
            if (! is_dir($dir)) {
                File::makeDirectory($dir, 0755, true, true);
            }

            $requestId = $entry['request_id'] ?? null;
            $userId = $entry['user_id'] ?? null;

            if (! app()->runningInConsole() && app()->bound('request')) {
                $request = request();
                if ($requestId === null) {
                    $attrId = $request->attributes->get('intern_request_id');
                    $headerId = $request->header('X-Request-Id');
                    $requestId = is_string($attrId) && $attrId !== ''
                        ? $attrId
                        : (is_string($headerId) && $headerId !== '' ? $headerId : null);
                }
                if ($userId === null && $request->user()) {
                    $userId = $request->user()->getKey();
                }
            }

            $rawContext = $entry['context'] ?? [];
            $sanitizedContext = is_array($rawContext)
                ? self::sanitizeArray($rawContext)
                : ['value' => self::sanitizeValue($rawContext)];

            $payload = [
                'timestamp' => $entry['timestamp'] ?? $now->toIso8601String(),
                'level' => strtolower((string) ($entry['level'] ?? 'info')),
                'channel' => strtolower((string) ($entry['channel'] ?? 'general')),
                'event' => (string) ($entry['event'] ?? 'log'),
                'message' => self::truncateString((string) ($entry['message'] ?? '')),
                'request_id' => $requestId,
                'user_id' => $userId,
                'company_id' => $entry['company_id'] ?? null,
                'document_number' => $entry['document_number'] ?? null,
                'status_code' => isset($entry['status_code']) ? (int) $entry['status_code'] : null,
                'duration_ms' => isset($entry['duration_ms']) ? round((float) $entry['duration_ms'], 2) : null,
                'context' => $sanitizedContext,
            ];

            $line = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($line === false) {
                return;
            }

            $filePath = self::filePathForDate($now->format('Y-m-d'));
            file_put_contents($filePath, $line.PHP_EOL, FILE_APPEND | LOCK_EX);
        } catch (Throwable) {
            // Logging must never interrupt application execution
        }
    }

    /**
     * List available intern log dates (YYYY-MM-DD), newest first.
     *
     * @return list<string>
     */
    public function listDates(): array
    {
        $dir = self::baseDir();
        if (! is_dir($dir)) {
            return [];
        }

        $files = glob($dir.'/intern-*.jsonl') ?: [];
        $dates = [];

        foreach ($files as $file) {
            $basename = basename($file);
            if (preg_match('/^intern-(\d{4}-\d{2}-\d{2})\.jsonl$/', $basename, $m)) {
                $dates[] = $m[1];
            }
        }

        rsort($dates, SORT_STRING);

        return array_values(array_unique($dates));
    }

    /**
     * Query intern JSONL logs with filters and pagination (newest first).
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     date: ?string,
     *     items: list<array<string, mixed>>,
     *     pagination: array{current_page: int, per_page: int, total: int, last_page: int}
     * }
     */
    public function query(array $filters = []): array
    {
        $availableDates = $this->listDates();
        $today = Carbon::now('America/Lima')->format('Y-m-d');

        $requestedDate = isset($filters['date']) && is_string($filters['date']) ? trim($filters['date']) : '';
        if ($requestedDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDate)) {
            $targetDate = $requestedDate;
        } else {
            $targetDate = in_array($today, $availableDates, true)
                ? $today
                : ($availableDates[0] ?? $today);
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($filters['per_page'] ?? 50)));

        $filePath = self::filePathForDate($targetDate);
        if (! is_file($filePath) || ! is_readable($filePath)) {
            return [
                'date' => $targetDate,
                'items' => [],
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => 0,
                    'last_page' => 1,
                ],
            ];
        }

        $levelFilter = isset($filters['level']) && is_string($filters['level']) ? strtolower(trim($filters['level'])) : '';
        $channelFilter = isset($filters['channel']) && is_string($filters['channel']) ? strtolower(trim($filters['channel'])) : '';
        $docFilter = isset($filters['document_number']) && is_string($filters['document_number']) ? strtolower(trim($filters['document_number'])) : '';
        $searchFilter = isset($filters['search']) && is_string($filters['search']) ? strtolower(trim($filters['search'])) : '';

        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false || $lines === []) {
            return [
                'date' => $targetDate,
                'items' => [],
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => 0,
                    'last_page' => 1,
                ],
            ];
        }

        // Newest entries first
        $lines = array_reverse($lines);
        $matched = [];

        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            if (! is_array($decoded)) {
                continue;
            }

            if ($levelFilter !== '' && strtolower((string) ($decoded['level'] ?? '')) !== $levelFilter) {
                continue;
            }

            if ($channelFilter !== '' && strtolower((string) ($decoded['channel'] ?? '')) !== $channelFilter) {
                continue;
            }

            if ($docFilter !== '') {
                $docValue = strtolower((string) ($decoded['document_number'] ?? ''));
                if ($docValue === '' || ! str_contains($docValue, $docFilter)) {
                    continue;
                }
            }

            if ($searchFilter !== '') {
                $haystack = strtolower(implode(' ', [
                    (string) ($decoded['event'] ?? ''),
                    (string) ($decoded['message'] ?? ''),
                    (string) ($decoded['channel'] ?? ''),
                    (string) ($decoded['document_number'] ?? ''),
                    (string) ($decoded['request_id'] ?? ''),
                    (string) ($decoded['company_id'] ?? ''),
                    (string) json_encode($decoded['context'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]));

                if (! str_contains($haystack, $searchFilter)) {
                    continue;
                }
            }

            $matched[] = $decoded;
        }

        $total = count($matched);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;
        $items = array_slice($matched, $offset, $perPage);

        return [
            'date' => $targetDate,
            'items' => $items,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }

    /**
     * Sanitize an associative/indexed array recursively.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function sanitizeArray(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $result[$key] = '[REDACTED]';

                continue;
            }

            $result[$key] = self::sanitizeValue($value);
        }

        return $result;
    }

    private static function sanitizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return self::sanitizeArray($value);
        }

        if (is_string($value)) {
            return self::truncateString($value);
        }

        if ($value instanceof Throwable) {
            return [
                'exception' => $value::class,
                'message' => self::truncateString($value->getMessage()),
                'code' => $value->getCode(),
            ];
        }

        if ($value instanceof Arrayable) {
            return self::sanitizeArray($value->toArray());
        }

        if ($value instanceof JsonSerializable) {
            return self::sanitizeValue($value->jsonSerialize());
        }

        if (is_object($value)) {
            return '[Object '.$value::class.']';
        }

        return $value;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(trim($key));
        if (in_array($normalized, self::SENSITIVE_KEYS, true)) {
            return true;
        }

        if ($normalized === 'has_password') {
            return false;
        }

        return str_ends_with($normalized, '_password')
            || str_ends_with($normalized, '_secret')
            || str_ends_with($normalized, '_token');
    }

    private static function truncateString(string $value): string
    {
        $byteLen = strlen($value);
        if ($byteLen <= self::MAX_STRING_LENGTH) {
            return $value;
        }

        $truncated = mb_substr($value, 0, self::MAX_STRING_LENGTH, 'UTF-8');

        return $truncated."... [TRUNCATED len={$byteLen}]";
    }

    private static function baseDir(): string
    {
        return storage_path('logs/intern');
    }

    private static function filePathForDate(string $date): string
    {
        return self::baseDir().'/intern-'.$date.'.jsonl';
    }
}
