<?php

namespace App\Http\Middleware;

use App\Services\InternLogService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class InternLogHttpMiddleware
{
    /**
     * Handle an incoming request and record structured HTTP logs (except /api/v1/admin/intern-logs*).
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = trim((string) $request->header('X-Request-Id', ''));
        if ($requestId === '') {
            $requestId = (string) Str::uuid();
        }

        $request->attributes->set('intern_request_id', $requestId);

        if ($request->is('api/v1/admin/intern-logs*')) {
            $response = $next($request);
            $response->headers->set('X-Request-Id', $requestId);

            return $response;
        }

        $start = hrtime(true);
        $response = $next($request);
        $durationMs = (hrtime(true) - $start) / 1_000_000;

        $response->headers->set('X-Request-Id', $requestId);

        $statusCode = $response->getStatusCode();
        $level = match (true) {
            $statusCode >= 500 => 'error',
            $statusCode >= 400 => 'warning',
            default => 'info',
        };

        $context = [
            'method' => $request->method(),
            'path' => '/'.$request->path(),
            'query' => $request->query(),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ];

        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $context['payload'] = $request->except(['certificate']);
        }

        if ($statusCode >= 400) {
            $rawContent = $response->getContent();
            if (is_string($rawContent) && $rawContent !== '') {
                $decoded = json_decode($rawContent, true);
                if (is_array($decoded)) {
                    $context['response_error'] = [
                        'message' => $decoded['message'] ?? null,
                        'errors' => $decoded['errors'] ?? null,
                    ];
                }
            }
        }

        $companyId = $request->input('company_id');
        if (! is_string($companyId) || $companyId === '') {
            $routeCompany = $request->route('company');
            $companyId = is_object($routeCompany) && isset($routeCompany->id)
                ? (string) $routeCompany->id
                : (is_string($routeCompany) ? $routeCompany : null);
        }

        $documentNumber = null;
        if ($request->filled('series') && $request->filled('correlative')) {
            $documentNumber = strtoupper((string) $request->input('series')).'-'.(string) $request->input('correlative');
        }

        InternLogService::log([
            'level' => $level,
            'channel' => 'http',
            'event' => 'http.request',
            'message' => sprintf('%s /%s -> %d', $request->method(), $request->path(), $statusCode),
            'request_id' => $requestId,
            'user_id' => $request->user()?->getKey(),
            'company_id' => $companyId,
            'document_number' => $documentNumber,
            'status_code' => $statusCode,
            'duration_ms' => $durationMs,
            'context' => $context,
        ]);

        return $response;
    }
}
