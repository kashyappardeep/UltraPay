<?php

namespace Tests\Feature;

use App\Models\DepositRequest;
use App\Models\KycVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class KycVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $kycStatus = 'pending'): User
    {
        return User::factory()->create([
            'status' => 'active',
            'kyc_status' => $kycStatus,
        ]);
    }

    private function kycFiles(): array
    {
        return [
            'photo' => UploadedFile::fake()->create('photo.jpg', 120, 'image/jpeg'),
            'aadhaar_card' => UploadedFile::fake()->create('aadhaar.jpg', 120, 'image/jpeg'),
            'pan_card' => UploadedFile::fake()->create('pan.png', 120, 'image/png'),
        ];
    }

    public function test_unverified_user_cannot_create_deposit(): void
    {
        Sanctum::actingAs($this->user('pending'));

        $response = $this->postJson('/api/deposit', ['amount' => 100]);

        $response->assertStatus(403);
        $response->assertJsonPath('success', false);
        $this->assertStringContainsString('KYC', $response->json('message'));
        $this->assertSame(0, DepositRequest::count());
    }

    public function test_verified_user_can_create_deposit(): void
    {
        Sanctum::actingAs($this->user('verified'));

        $response = $this->postJson('/api/deposit', ['amount' => 100]);

        $response->assertStatus(201);
        $this->assertSame(1, DepositRequest::count());
    }

    public function test_kyc_submission_requires_photo_aadhaar_and_pan(): void
    {
        Sanctum::actingAs($this->user());
        $files = $this->kycFiles();
        unset($files['pan_card']);

        $response = $this->post('/api/kyc', $files, ['Accept' => 'application/json']);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('pan_card');
    }

    public function test_user_can_submit_kyc_documents(): void
    {
        Storage::fake('local');
        $user = $this->user();
        Sanctum::actingAs($user);

        $response = $this->post('/api/kyc', $this->kycFiles(), [
            'Accept' => 'application/json',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.kyc.status', 'verified');
        $response->assertJsonPath('data.kyc.has_submission', true);

        $submission = KycVerification::where('user_id', $user->id)->firstOrFail();
        $this->assertSame($user->id, $submission->user_id);
        $this->assertSame('verified', $submission->status);
        Storage::disk('local')->assertExists($submission->photo_path);
        Storage::disk('local')->assertExists($submission->aadhaar_path);
        Storage::disk('local')->assertExists($submission->pan_path);
        $this->assertSame('verified', $user->fresh()->kyc_status);
    }

    public function test_kyc_submission_unlocks_add_funds_immediately(): void
    {
        Storage::fake('local');
        $user = $this->user();
        Sanctum::actingAs($user);

        $this->post('/api/kyc', $this->kycFiles(), [
            'Accept' => 'application/json',
        ])->assertStatus(201);

        $response = $this->postJson('/api/deposit', ['amount' => 100]);

        $response->assertStatus(201);
        $this->assertSame(1, DepositRequest::count());
    }

    public function test_user_cannot_submit_kyc_again_after_completion(): void
    {
        Storage::fake('local');
        $user = $this->user();
        Sanctum::actingAs($user);

        $this->post('/api/kyc', $this->kycFiles(), [
            'Accept' => 'application/json',
        ])->assertStatus(201);

        $second = $this->post('/api/kyc', $this->kycFiles(), [
            'Accept' => 'application/json',
        ]);

        $second->assertStatus(409);
        $second->assertJsonPath('success', false);
        $this->assertSame(1, KycVerification::where('user_id', $user->id)->count());
    }

    public function test_verified_user_cannot_resubmit_kyc(): void
    {
        Sanctum::actingAs($this->user('verified'));

        $response = $this->post('/api/kyc', $this->kycFiles(), [
            'Accept' => 'application/json',
        ]);

        $response->assertStatus(409);
    }

    public function test_existing_submission_blocks_kyc_resubmission(): void
    {
        $user = $this->user('pending');
        KycVerification::create([
            'user_id' => $user->id,
            'photo_path' => 'kyc/1/photo.jpg',
            'aadhaar_path' => 'kyc/1/aadhaar.jpg',
            'pan_path' => 'kyc/1/pan.png',
            'status' => 'pending',
            'submitted_at' => now(),
        ]);
        Sanctum::actingAs($user);

        $response = $this->post('/api/kyc', $this->kycFiles(), [
            'Accept' => 'application/json',
        ]);

        $response->assertStatus(409);
    }

    public function test_kyc_status_returns_submission_details(): void
    {
        $user = $this->user('verified');
        KycVerification::create([
            'user_id' => $user->id,
            'photo_path' => 'kyc/1/photo.jpg',
            'aadhaar_path' => 'kyc/1/aadhaar.jpg',
            'pan_path' => 'kyc/1/pan.png',
            'status' => 'verified',
            'submitted_at' => now(),
            'reviewed_at' => now(),
        ]);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/kyc');

        $response->assertStatus(200);
        $response->assertJsonPath('data.kyc.status', 'verified');
        $response->assertJsonPath('data.kyc.has_submission', true);
    }
}
