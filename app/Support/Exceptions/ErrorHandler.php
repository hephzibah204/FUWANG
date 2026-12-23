<?php

namespace App\Support\Exceptions;

use App\Exceptions\AppException;
use App\Exceptions\ValidationException as CustomValidationException;
use Illuminate\Auth\AuthenticationException as LaravelAuthException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException as LaravelValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ErrorHandler
{
    /**
     * Register global exception handling logic.
     */
    public static function register(Exceptions $exceptions): void
    {
        // Custom report logic
        $exceptions->report(function (Throwable $e) {
            self::reportException($e);
            return true; // continue to default Laravel logging
        });

        // Custom render logic
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($e instanceof \App\Exceptions\ServiceNotConfiguredException) {
                return response()->view('errors.service_not_configured', [
                    'message' => $e->getUserMessage(),
                    'reference_id' => $request->attributes->get('correlation_id', 'unknown')
                ], $e->getCode() ?: 503);
            }

            // Unhandled 500s email the admin (queued, deduplicated).
            // The customer copy may say so only when that email was
            // actually queued or had just been queued for the same
            // error; otherwise the plain copy is used.
            $adminNotified = false;
            if (self::statusFor($e) >= 500) {
                $result = app(\App\Services\AdminErrorNotifier::class)->notify($e, $request);
                $adminNotified = $result !== \App\Services\AdminErrorNotifier::UNAVAILABLE;
            }

            if ($request->is('api/*') || $request->wantsJson()) {
                return self::renderJsonResponse($e, $request, $adminNotified);
            }
            return null; // Fallback to Laravel's default HTML response
        });
    }

    /**
     * Log exceptions with proper severity and context.
     */
    protected static function reportException(Throwable $e): void
    {
        // Prevent logging expected validation errors unless debug is true
        if ($e instanceof LaravelValidationException || $e instanceof CustomValidationException) {
            if (!config('app.debug')) {
                return;
            }
        }

        // The request is not bound when an exception is reported from the
        // console (artisan commands, queue workers, scheduler) — calling
        // request() there throws and takes the whole command down with it.
        $request = (!app()->runningInConsole() && app()->bound('request')) ? request() : null;

        $correlationId = $request?->attributes->get('correlation_id', 'unknown') ?? 'unknown';

        $logData = [
            'correlation_id' => $correlationId,
            'url' => $request?->fullUrl() ?? 'console',
            'method' => $request?->method() ?? 'CLI',
            'ip' => $request?->ip() ?? 'console',
            'exception' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ];

        // Add sanitized request payload
        $payload = $request ? \App\Support\LogRedactor::redact($request->all()) : [];
        if (!empty($payload)) {
            $logData['request_payload'] = $payload;
        }

        if ($e instanceof AppException) {
            $severity = $e->getSeverity();
            $logData['error_type'] = $e->getErrorType();
            $logData['user_message'] = $e->getUserMessage();
            $logData = array_merge($logData, $e->getContextData());
        } else {
            $severity = static::determineSeverity($e);
        }

        // Avoid logging sensitive information
        $safeLogData = static::sanitizeLogData($logData);

        // Resolve the logger from the container instead of the Log facade:
        // when an exception is reported during console bootstrap or
        // teardown, the facade root is not set and a facade call here
        // throws "A facade root has not been set", masking the real
        // exception and killing the artisan command. The reporter must
        // never take the process down, so failures fall back to error_log.
        try {
            app('log')->log($severity, $e->getMessage(), $safeLogData);
        } catch (Throwable) {
            error_log('ErrorHandler fallback: ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * Determine logging severity based on exception type.
     */
    protected static function determineSeverity(Throwable $e): string
    {
        if ($e instanceof HttpExceptionInterface) {
            $code = $e->getStatusCode();
            if ($code >= 500) return 'error';
            if ($code === 404 || $code === 403 || $code === 401) return 'warning';
            return 'info';
        }

        return 'error';
    }

    /**
     * Render standardized JSON response for APIs.
     */
    protected static function statusFor(Throwable $e): int
    {
        if ($e instanceof LaravelValidationException) {
            return 422;
        }
        if ($e instanceof LaravelAuthException) {
            return 401;
        }
        if ($e instanceof AppException) {
            return $e->getCode() ?: 500;
        }
        if ($e instanceof HttpExceptionInterface) {
            return $e->getStatusCode();
        }

        return 500;
    }

    protected static function renderJsonResponse(Throwable $e, Request $request, bool $adminNotified = false)
    {
        $correlationId = $request->attributes->get('correlation_id');
        $serverErrorMessage = $adminNotified
            ? __('errors.server_error_notified')
            : __('errors.server_error');

        $response = [
            'status' => false,
            'error' => [
                'type' => 'server_error',
                'message' => $serverErrorMessage,
                'reference_id' => $correlationId,
            ]
        ];

        $statusCode = 500;

        // Handle JSON Parsing errors (malformed JSON)
        if (($e instanceof \Symfony\Component\HttpKernel\Exception\BadRequestHttpException || $e instanceof \Symfony\Component\HttpFoundation\Exception\JsonException || $e instanceof \JsonException) && (str_contains(strtolower($e->getMessage()), 'json') || $e instanceof \JsonException || $e instanceof \Symfony\Component\HttpFoundation\Exception\JsonException)) {
            $statusCode = 400;
            $response['error']['type'] = 'invalid_json';
            $response['error']['message'] = __('errors.invalid_json');
        }
        // Handle custom application exceptions
        elseif ($e instanceof AppException) {
            $statusCode = $e->getCode() ?: 500;
            $response['error']['type'] = $e->getErrorType();
            $response['error']['message'] = $e->getUserMessage();
            
            if ($e instanceof CustomValidationException) {
                $response['error']['details'] = $e->getValidationErrors();
            }
            
            if (config('app.debug')) {
                $response['error']['debug_message'] = $e->getMessage();
            }
        } 
        // Handle Laravel validation exceptions
        elseif ($e instanceof LaravelValidationException) {
            $statusCode = 422;
            $response['error']['type'] = 'validation_error';
            $response['error']['message'] = __('errors.validation');
            $response['error']['details'] = $e->errors();
        } 
        // Handle Laravel authentication exceptions
        elseif ($e instanceof LaravelAuthException) {
            $statusCode = 401;
            $response['error']['type'] = 'authentication_error';
            $response['error']['message'] = __('errors.authentication');
        }
        // Handle HTTP exceptions (like 404 Not Found)
        elseif ($e instanceof HttpExceptionInterface) {
            $statusCode = $e->getStatusCode();
            $response['error']['type'] = static::getTypeForHttpCode($statusCode);
            $response['error']['message'] = $statusCode >= 500
                ? $serverErrorMessage
                : static::getMessageForHttpCode($statusCode);
        }

        // Add trace and raw message in debug mode for unexpected errors
        if (config('app.debug') && !($e instanceof AppException)) {
            $response['error']['debug_message'] = $e->getMessage();
            $response['error']['trace'] = collect($e->getTrace())->take(5)->toArray();
        }

        // Mirror the user-facing message (and the field errors, when
        // any) at the top level, in the standard Laravel shape. The
        // platform's own pages and most HTTP clients read `message`
        // and `errors`; without them, a validation failure whose exact
        // field error is known still surfaces in the UI as a generic
        // "An error occurred" banner. The `error` block above is kept
        // unchanged for existing consumers.
        $response['message'] = $response['error']['message'];
        if (! empty($response['error']['details']) && is_array($response['error']['details'])) {
            $response['errors'] = $response['error']['details'];

            if ($e instanceof LaravelValidationException) {
                $firstError = collect($response['error']['details'])->flatten()->first();
                if (is_string($firstError) && $firstError !== '') {
                    $response['message'] = $firstError;
                }
            }
        }

        $response['error']['code'] = ['authentication_error'=>'unauthorized','authorization_error'=>'forbidden','validation_error'=>'validation_error'][$response['error']['type']] ?? $response['error']['type'];
        $response['error']['request_id'] = $correlationId;
        $json = response()->json($response, $statusCode);
        $json->headers->set('X-Correlation-ID', (string) $correlationId);
        $json->headers->set('X-Content-Type-Options', 'nosniff');
        $json->headers->set('X-Frame-Options', 'DENY');
        $json->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $json->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        if ($request->isSecure()) $json->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        if ($statusCode === 401) $json->headers->set('WWW-Authenticate', 'Bearer');
        if ($e instanceof HttpExceptionInterface) {
            foreach ($e->getHeaders() as $hk => $hv) $json->headers->set($hk, $hv);
        }
        if ($statusCode === 429 && !$json->headers->has('Retry-After')) $json->headers->set('Retry-After', '60');
        return $json;
    }

    protected static function getTypeForHttpCode(int $code): string
    {
        return match($code) {
            400 => 'bad_request',
            401 => 'unauthorized',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            422 => 'unprocessable_entity',
            429 => 'too_many_requests',
            503 => 'service_unavailable',
            default => 'server_error'
        };
    }

    protected static function getMessageForHttpCode(int $code): string
    {
        return match($code) {
            400 => __('errors.bad_request'),
            401 => __('errors.authentication'),
            403 => __('errors.authorization'),
            404 => __('errors.not_found'),
            405 => __('errors.method_not_allowed'),
            429 => __('errors.too_many_requests'),
            503 => __('errors.service_unavailable'),
            default => __('errors.server_error')
        };
    }

    /**
     * Filter out sensitive keys from context data before logging.
     */
    protected static function sanitizeLogData(array $data): array
    {
        return \App\Support\LogRedactor::redact($data);
        $sensitiveKeys = ['password'];
        
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = static::sanitizeLogData($value);
            } elseif (is_string($key)) {
                foreach ($sensitiveKeys as $sensitiveKey) {
                    if (str_contains(strtolower($key), $sensitiveKey)) {
                        $data[$key] = '[REDACTED]';
                        break;
                    }
                }
            }
        }
        
        return $data;
    }
}
