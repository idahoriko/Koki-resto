<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Submission;
use App\Staff\SubmissionSummary;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $device = $request->attributes->get('device');
        $staff = $request->attributes->get('staff');

        return Inertia::render('staf/Home', [
            'device' => ['name' => $device->name, 'kind' => $device->kind, 'outlet' => $device->outlet->name],
            'staff' => ['name' => $staff->name, 'role' => $staff->role],
            'recent' => Submission::with('staffMember:id,name')
                ->where('outlet_id', $device->outlet_id)
                ->where('created_at', '>=', now(config('app.display_timezone'))->startOfDay()->utc())
                ->latest()
                ->limit(10)
                ->get()
                ->map(fn ($s) => SubmissionSummary::for($s)),
        ]);
    }
}
