<?php

namespace App\Http\Controllers\Staff\Concerns;

use App\Models\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Shared by the staff saves that can come from the device queue (Catat waste, Terima barang): when the input was
 * recorded, and the answer for a page form (redirect) or for the device queue (JSON).
 */
trait AnswersSave
{
    /**
     * When staff recorded the input. A queued input reports its age by the device clock (age_seconds), so a wrong
     * clock on the phone does not matter. Never before the staff member signed in, never in the future.
     */
    protected function recordedAt(Request $request): Carbon
    {
        $request->validate(['age_seconds' => ['nullable', 'integer', 'min:0']], [], ['age_seconds' => 'umur catatan']);

        $at = now()->subSeconds((int) $request->input('age_seconds', 0));
        $signedIn = $request->attributes->get('staff_signed_in_at');

        return $signedIn && $at->lt($signedIn) ? $signedIn->copy() : $at;
    }

    protected function saved(Request $request, Submission $submission, bool $created, string $notice): JsonResponse|RedirectResponse
    {
        $device = $request->attributes->get('device');
        $staff = $request->attributes->get('staff');
        $session = $request->session();

        // A shared tablet locks after an input of the person signed in on it, so the next person enters their own
        // PIN. A late input from the queue of someone else leaves whoever is signed in now alone.
        $locked = $device->isTablet()
            && $session->get('staff.device_id') === $device->id
            && $session->get('staff.member_id') === $staff->id;
        if ($locked) {
            $session->forget('staff');
        }

        if ($request->expectsJson()) {
            // Only a save the staff member is waiting for shows the notice on the next page; a queued input sent
            // later in the background would surprise whoever uses the device then.
            if ($request->hasHeader('X-Outbox-Now')) {
                $session->flash('notice', $notice);
            }

            return response()->json([
                'client_ref' => $submission->client_ref,
                'status' => $submission->status->value,
                'notice' => $notice,
                'locked' => $locked,
            ], $created ? 201 : 200);
        }

        return redirect()->route($locked ? 'staf.login' : 'staf.home')->with('notice', $notice);
    }
}
