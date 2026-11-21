<?php

namespace App\Http\Controllers;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Submission;
use App\Submissions\RecordSubmission;
use App\Submissions\SubmissionType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class SubmissionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            Submission::with('outlet:id,name')->latest()->limit(100)->get()
        );
    }

    public function store(Request $request, RecordSubmission $record): JsonResponse
    {
        $data = $request->validate([
            'client_ref' => ['required', 'string', 'max:64'],
            'type' => ['required', Rule::enum(SubmissionType::class)],
            // Outlet must belong to the caller's tenant; the scoped query enforces it.
            'outlet_id' => ['required', 'integer', function ($attr, $value, $fail) {
                if (! Outlet::whereKey($value)->exists()) {
                    $fail('Outlet tidak ditemukan.');
                }
            }],
            'payload' => ['required', 'array'],
            // Waste is priced on the server from the tenant's own product catalog.
            'payload.product_id' => ['exclude_unless:type,waste', 'required', 'integer', function ($attr, $value, $fail) {
                if (! Product::whereKey($value)->where('active', true)->exists()) {
                    $fail('Bahan tidak ditemukan.');
                }
            }],
            'payload.quantity' => ['exclude_unless:type,waste', 'required', 'numeric', 'gt:0', 'max:10000'],
        ]);

        // Photos come only through the staff screens, which store the file themselves; a path sent here is ignored.
        $data['payload'] = Arr::except($data['payload'], ['photo_path']);

        [$submission, $created] = $record->handle([...$data, 'user_id' => $request->user()->id]);

        return response()->json($submission, $created ? 201 : 200);
    }
}
