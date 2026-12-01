<?php

namespace App\Http\Middleware;

use App\Models\Submission;
use App\Submissions\SubmissionStatus;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
            ],
            'flash' => [
                'notice' => fn () => $request->session()->get('notice'),
                'pairing' => fn () => $request->session()->get('pairing'),
                // A new staff PIN, shown once to back office.
                'pin' => fn () => $request->session()->get('pin'),
                // client_ref of the input just saved, so a device can drop its local draft of exactly that input.
                'saved' => fn () => $request->session()->get('saved'),
            ],
            // Inputs waiting for a decision, next to the approvals menu. Only for roles that decide; scoped to the tenant.
            'heldCount' => fn () => $request->user() && Gate::forUser($request->user())->allows('decide-submissions')
                ? Submission::where('status', SubmissionStatus::Held)->count()
                : null,
        ]);
    }
}
