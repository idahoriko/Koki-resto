<?php

namespace App\Http\Controllers;

use App\BackOffice\OutletOverview;
use App\Models\Submission;
use App\Submissions\RetrySubmission;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Back office home, "Hari ini" (layout D): every outlet at a glance, and what needs attention. */
class DashboardController extends Controller
{
    public function index(Request $request, OutletOverview $overview): Response
    {
        return Inertia::render('Dashboard', [
            ...$overview->build(),
            'canDecide' => Gate::allows('decide-submissions'),
        ]);
    }

    /** An input that failed to reach Odoo, queued once more. Route binding keeps it to this tenant. */
    public function retry(Submission $submission, RetrySubmission $retry): RedirectResponse
    {
        Gate::authorize('decide-submissions');

        $retry->handle($submission);

        return back()->with('notice', 'Dikirim ulang ke Odoo.');
    }
}
