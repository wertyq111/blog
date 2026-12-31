<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
        'api_key',
        'new_api_key',
        'service_token',
        'admin_token',
        'sync_token',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->renderable(function (RadarServiceException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'data' => $exception->detail,
            ], $exception->statusCode);
        });

        $this->reportable(function (Throwable $e) {
            //
        });
    }
}
