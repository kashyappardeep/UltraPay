<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\RechargeController;
use App\Models\CoinRate;
use App\Models\Recharge;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TmpRechargeAnbDeductionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $providerMode = 'pending';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ultrapay.a1topup_username' => 'test-user',
            'ultrapay.a1topup_password' => 'test-pass',
        ]);

        CoinRate::create([
            'symbol' => 'ANB',
            'usdt_rate' => '0.01200000',
            'usdt_inr' => '83.0000',
            'inr_rate' => '4.42500000',
        ]);

        $this->user = User::factory()->create(['status' => 'active']);
        $this->setBalance('100.00000000');
    }

    private function setBalance(string $balance, string $withdrawal = '0.00000000'): void
    {
        DB::table('users')->where('id', $this->user->id)->update([
            'balance' => $balance,
            'withdrawal_balance' => $withdrawal,
        ]);
    }

    private function balance(): float
    {
        return (float) DB::table('users')->where('id', $this->user->id)->value('balance');
    }

    private function withdrawal(): float
    {
        return (float) DB::table('users')->where('id', $this->user->id)->value('withdrawal_balance');
    }

    private function fakeProvider(string $kind): void
    {
        $this->providerMode = $kind;

        Http::fake(function () {
            $payload = match ($this->providerMode) {
                'success' => ['success' => true, 'status' => 'Success', 'txid' => 'TX123'],
                'failed' => ['success' => false, 'status' => 'Failure', 'message' => 'Rejected by operator'],
                default => ['success' => 'Pending', 'status' => 'Pending'],
            };

            return Http::response($payload, 200);
        });
    }

    private function rechargePayload(string $orderId): array
    {
        return [
            'order_id' => $orderId,
            'number' => '9576977232',
            'circle_code' => 'MP',
            'operator_code' => 'airtel',
            'amount' => 22,
        ];
    }

    public function test_pending_recharge_does_not_deduct_anb(): void
    {
        $this->fakeProvider('pending');
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/recharge', $this->rechargePayload('up-pending-1'));

        $response->assertStatus(202);
        $response->assertJsonPath('data.status', 'pending');
        $this->assertEqualsWithDelta(100.0, $this->balance(), 1e-8);
        $this->assertEqualsWithDelta(0.0, $this->withdrawal(), 1e-8);
        $this->assertSame(0, WalletTransaction::count());
        $this->assertNull(Recharge::first()->anb_debited_at);
    }

    public function test_success_recharge_deducts_anb_once(): void
    {
        $this->fakeProvider('success');
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/recharge', $this->rechargePayload('up-success-1'));

        $response->assertStatus(200);
        $response->assertJsonPath('data.status', 'success');

        $anb = (float) $response->json('data.anb_amount');
        $this->assertGreaterThan(0, $anb);
        $this->assertEqualsWithDelta(100.0 - $anb, $this->balance(), 1e-8);
        $this->assertEqualsWithDelta($anb, $this->withdrawal(), 1e-8);
        $this->assertSame(1, WalletTransaction::count());
        $this->assertEqualsWithDelta(-$anb, (float) WalletTransaction::first()->amount, 1e-8);
        $this->assertNotNull(Recharge::first()->anb_debited_at);
    }

    public function test_failed_recharge_does_not_deduct_anb(): void
    {
        $this->fakeProvider('failed');
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/recharge', $this->rechargePayload('up-failed-1'));

        $response->assertStatus(200);
        $response->assertJsonPath('data.status', 'failed');
        $this->assertEqualsWithDelta(100.0, $this->balance(), 1e-8);
        $this->assertEqualsWithDelta(0.0, $this->withdrawal(), 1e-8);
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_insufficient_balance_is_rejected_without_creating_order(): void
    {
        $this->fakeProvider('success');
        $this->setBalance('1.00000000');
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/recharge', $this->rechargePayload('up-low-1'));

        $response->assertStatus(422);
        $this->assertStringContainsString('Insufficient balance', $response->json('message'));
        $this->assertSame(0, Recharge::count());
        $this->assertEqualsWithDelta(1.0, $this->balance(), 1e-8);
    }

    public function test_status_endpoint_deducts_anb_when_provider_says_success(): void
    {
        $this->fakeProvider('pending');
        Sanctum::actingAs($this->user);

        $create = $this->postJson('/api/recharge', $this->rechargePayload('up-later-1'));
        $create->assertStatus(202);
        $anb = (float) $create->json('data.anb_amount');
        $this->assertEqualsWithDelta(100.0, $this->balance(), 1e-8);

        $this->fakeProvider('success');
        $status = $this->getJson('/api/recharge/up-later-1/status');

        $status->assertStatus(200);
        $status->assertJsonPath('data.status', 'success');
        $this->assertEqualsWithDelta(100.0 - $anb, $this->balance(), 1e-8);
        $this->assertEqualsWithDelta($anb, $this->withdrawal(), 1e-8);
        $this->assertSame(1, WalletTransaction::count());
    }

    public function test_legacy_held_order_is_refunded_when_failed(): void
    {
        $this->setBalance('90.00000000');
        $recharge = Recharge::create([
            'order_id' => 'legacy-fail-1',
            'user_id' => $this->user->id,
            'number' => '9576977232',
            'circle_code' => 'MP',
            'operator_code' => 'airtel',
            'amount' => 22,
            'status' => 'processing',
            'anb_amount' => '10.00000000',
            'anb_rate' => '4.42500000',
            'anb_debited_at' => now(),
        ]);

        app(RechargeController::class)->settle($recharge, 'failed');

        $this->assertEqualsWithDelta(100.0, $this->balance(), 1e-8);
        $this->assertSame('failed', $recharge->fresh()->status);
        $this->assertNotNull($recharge->fresh()->refunded_at);
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_legacy_held_order_is_not_deducted_twice_on_success(): void
    {
        $this->setBalance('90.00000000');
        $recharge = Recharge::create([
            'order_id' => 'legacy-ok-1',
            'user_id' => $this->user->id,
            'number' => '9576977232',
            'circle_code' => 'MP',
            'operator_code' => 'airtel',
            'amount' => 22,
            'status' => 'processing',
            'anb_amount' => '10.00000000',
            'anb_rate' => '4.42500000',
            'anb_debited_at' => now(),
        ]);

        app(RechargeController::class)->settle($recharge, 'success');

        $this->assertEqualsWithDelta(90.0, $this->balance(), 1e-8);
        $this->assertEqualsWithDelta(10.0, $this->withdrawal(), 1e-8);
        $this->assertSame(1, WalletTransaction::count());
    }

    public function test_settle_success_is_idempotent(): void
    {
        $this->fakeProvider('pending');
        Sanctum::actingAs($this->user);

        $this->postJson('/api/recharge', $this->rechargePayload('up-idem-1'))->assertStatus(202);

        $recharge = Recharge::where('order_id', 'up-idem-1')->first();
        $anb = (float) $recharge->anb_amount;

        app(RechargeController::class)->settle($recharge, 'success');
        app(RechargeController::class)->settle($recharge, 'success');

        $this->assertEqualsWithDelta(100.0 - $anb, $this->balance(), 1e-8);
        $this->assertSame(1, WalletTransaction::count());
    }

    public function test_sync_pending_command_settles_pending_recharge(): void
    {
        $this->fakeProvider('pending');
        Sanctum::actingAs($this->user);

        $this->postJson('/api/recharge', $this->rechargePayload('up-cmd-1'))->assertStatus(202);
        $anb = (float) Recharge::where('order_id', 'up-cmd-1')->first()->anb_amount;
        $this->assertEqualsWithDelta(100.0, $this->balance(), 1e-8);

        $this->fakeProvider('success');
        $this->artisan('recharge:sync-pending', ['--older-than' => 0])->assertSuccessful();

        $this->assertSame('success', Recharge::where('order_id', 'up-cmd-1')->first()->status);
        $this->assertEqualsWithDelta(100.0 - $anb, $this->balance(), 1e-8);
        $this->assertEqualsWithDelta($anb, $this->withdrawal(), 1e-8);
        $this->assertSame(1, WalletTransaction::count());
    }
}
