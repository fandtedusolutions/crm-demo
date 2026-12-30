<?php

namespace App\Http\Controllers\API\Public;

use App\Http\Controllers\Controller;
use App\Services\AbsoluteAPlusLeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AbsoluteAPlusLeadController extends Controller
{
    public function store(Request $request, AbsoluteAPlusLeadService $leads): JsonResponse
    {
        try {
            $payload = $request->validate([
                'name' => ['required', 'string', 'max:150'],
                'phone' => ['required', 'string', 'max:20'],
                'email' => ['required', 'email', 'max:150'],
                'source' => ['nullable', 'string', 'max:150'],
                'registration_number' => ['nullable', 'string', 'max:50'],
                'class' => ['required', 'string', 'max:50'],
                'stream' => ['nullable', 'string', 'max:50'],
                'district' => ['nullable', 'string', 'max:100'],
                'fields' => ['nullable', 'array'],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed.',
                'errors' => $e->errors(),
            ], 422);
        }

        $digits = preg_replace('/\D+/', '', $payload['phone']) ?? '';
        if (strlen($digits) < 7 || strlen($digits) > 20) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed.',
                'errors' => ['phone' => ['Please provide a valid phone number (7-20 digits).']],
            ], 422);
        }

        try {
            $result = $leads->store($payload);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage() ?: 'Lead could not be created.',
                'errors' => $e->errors(),
            ], 422);
        }

        $lead = $result['lead'];

        return response()->json([
            'status' => 'success',
            'already_exists' => $result['already_exists'],
            'message' => $result['already_exists']
                ? 'Lead already exists for this phone and Absolute A+ course.'
                : 'Lead created from Absolute A+ successfully.',
            'data' => [
                'lead_id' => $lead->id,
                'name' => $lead->title,
                'phone' => $lead->phone,
                'email' => $lead->email,
                'course_id' => $lead->course_id,
                'course' => $lead->course?->title,
                'lead_status_id' => $lead->lead_status_id,
                'lead_status' => $lead->leadStatus?->title,
                'lead_source_id' => $lead->lead_source_id,
                'lead_source' => $lead->leadSource?->title,
                'telecaller_id' => $lead->telecaller_id,
                'qualification' => $lead->qualification,
                'place' => $lead->place,
                'is_from_absolute_aplus' => (int) ($lead->is_from_absolute_aplus ?? 0),
            ],
        ], $result['already_exists'] ? 200 : 201);
    }
}
