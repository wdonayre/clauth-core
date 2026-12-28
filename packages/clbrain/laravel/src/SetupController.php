<?php
declare(strict_types=1);

namespace CLBrain\Laravel;

use CLBrain\Setup;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /clbrain/setup` and `GET /clbrain/accounts` (0.3.0), signed by CLBrain with CLBRAIN_SETUP_KEY.
 * Only registered when the key is set. No session, no CSRF: the signature is the check.
 */
final class SetupController
{
    public function __invoke(Request $request, DatabaseManager $db): JsonResponse
    {
        $path = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);
        [$status, $answer] = Setup::handle(
            (string) config('clbrain.setup_key', ''),
            $request->getMethod(),
            $path,
            (string) $request->getContent(),
            $request->header('X-CLBrain-Timestamp'),
            $request->header('X-CLBrain-Signature'),
            function (array $s) use ($db) {
                Settings::store($db, config('clbrain.connection'), $s);

                return "Saved: this app now sends to brain {$s['brain']}" . ($s['accounts'] ? ' for ' . implode(', ', $s['accounts']) : '') . '.';
            },
            fn () => Brain::listAccounts(),
        );

        return new JsonResponse($answer, $status);
    }
}
