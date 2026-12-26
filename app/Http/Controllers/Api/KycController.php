<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KycVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class KycController extends Controller
{
    use ApiResponse;

    /** GET /api/kyc -> current KYC status + latest submission info */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->fresh();
        $submission = $user->kycVerification;

        return $this->ok('KYC status.', [
            'kyc' => [
                'status' => $user->kyc_status,
                'has_submission' => $submission !== null,
                'submitted_at' => $submission?->submitted_at?->toIso8601String(),
                'reviewed_at' => $submission?->reviewed_at?->toIso8601String(),
                'rejection_reason' => $submission?->rejection_reason,
            ],
        ]);
    }

    /**
     * POST /api/kyc (multipart)
     * files: photo, aadhaar_card, pan_card
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user()->fresh();

        if ($user->isKycVerified() || $user->kycVerification()->exists()) {
            return $this->fail('Your KYC is already completed and cannot be submitted again.', 409);
        }

        $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'aadhaar_card' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'pan_card' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'photo.required' => 'Please upload your photo.',
            'aadhaar_card.required' => 'Please upload your Aadhaar card.',
            'pan_card.required' => 'Please upload your PAN card.',
            'photo.mimes' => 'Photo must be a JPG, PNG or WEBP image.',
            'aadhaar_card.mimes' => 'Aadhaar card must be a JPG, PNG or WEBP image.',
            'pan_card.mimes' => 'PAN card must be a JPG, PNG or WEBP image.',
            'photo.max' => 'Photo must be 5 MB or smaller.',
            'aadhaar_card.max' => 'Aadhaar card must be 5 MB or smaller.',
            'pan_card.max' => 'PAN card must be 5 MB or smaller.',
        ]);

        $disk = Storage::disk('local');
        $stored = [];
        try {
            foreach (['photo' => 'photo_path', 'aadhaar_card' => 'aadhaar_path', 'pan_card' => 'pan_path'] as $field => $column) {
                $file = $request->file($field);
                $extension = strtolower($file->extension() ?: 'jpg');
                $path = $file->storeAs(
                    'kyc/'.$user->id,
                    $field.'_'.Str::random(16).'.'.$extension,
                    'local'
                );
                if (! $path) {
                    throw new \RuntimeException('KYC file could not be stored.');
                }
                $stored[$column] = $path;
            }
        } catch (Throwable $e) {
            report($e);
            $disk->delete(array_values($stored));

            return $this->fail('Could not save your KYC documents. Please try again.', 500);
        }

        try {
            $submission = DB::transaction(function () use ($user, $stored) {
                $submission = KycVerification::create([
                    'user_id' => $user->id,
                    ...$stored,
                    'status' => 'verified',
                    'rejection_reason' => null,
                    'submitted_at' => now(),
                    'reviewed_at' => now(),
                ]);

                $user->forceFill(['kyc_status' => 'verified'])->save();

                return $submission;
            });
        } catch (Throwable $e) {
            report($e);
            $disk->delete(array_values($stored));

            return $this->fail('Could not save your KYC documents. Please try again.', 500);
        }

        return $this->ok(
            'KYC verification completed.',
            ['kyc' => $submission->toApi()],
            201
        );
    }
}
