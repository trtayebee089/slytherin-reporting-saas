<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/**
 * Error responses in the same shape as the Nuxt mock server (h3's createError):
 *   { statusCode, statusMessage, message, errors? }
 * The HTTP reason phrase carries the message too, because the front end shows
 * FetchError.statusMessage to users.
 */
final class ApiError
{
    public static function response(int $status, string $message, ?array $errors = null): JsonResponse
    {
        $body = ['statusCode' => $status, 'statusMessage' => $message, 'message' => $message];
        if ($errors !== null) {
            $body['errors'] = $errors;
        }
        $response = new JsonResponse($body, $status);
        // Reason phrases must be a single line of visible ASCII
        $phrase = trim(preg_replace('/[^\x20-\x7E]/', '', $message) ?? '');
        if ($phrase !== '' && $status < 500) {
            $response->setStatusCode($status, mb_substr($phrase, 0, 120));
        }

        return $response;
    }
}
