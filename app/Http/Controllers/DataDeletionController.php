<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use Illuminate\Http\Request;

/** Public "Delete your data" page. Facebook requires one, and sends people here with a reference after a request. */
class DataDeletionController
{
    public function __invoke(Request $request)
    {
        $ref = (string) $request->query('ref');
        $done = preg_match('/^[a-z0-9]{20}$/', $ref)
            ? AuditEvent::where('event', 'security.social_data_deleted')->where('after->ref', $ref)->first() : null;

        return view('pages.data-deletion', ['ref' => $ref, 'done' => $done]);
    }
}
