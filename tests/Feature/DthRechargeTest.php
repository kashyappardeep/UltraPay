<?php

namespace Tests\Feature;

use App\Models\CoinRate;
use App\Models\Recharge;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DthRechargeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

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
        DB::table('users')->where('id', $this->user->id)->update([
            'balance' => '100.00000000',
            'withdrawal_balance' => '0.00000000',
        ]);
    }

    private array $providerPayload = ['success' => 'Pending', 'status' => 'Pending'];

    private function fakeProvider(array $payload): void
    {
        $this->providerPayload = $payload;
        Http::fake(fn () => Http::response($this->providerPayload, 200));
    }

    private function payload(string $orderId): array
    {
        return [
            'order_id' => $orderId,
            'number' => '1234567890',
            'operator_code' => 'TTV',
            'amount' => 299,
        ];
    }

    private function balance(): float
    {
        return (float) DB::table('users')->where('id', $this->user->id)->value('balance');
    }

    public function test_dth_success_deducts_anb_and_marks_order_as_dth(): void
    {
        $this->fakeProvider(['success' => true, 'status' => 'Success', 'txid' => 'DTH123']);
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/dth', $this->payload('up-dth-ok-1'));

        $response->assertStatus(200);
        $response->assertJsonPath('data.status', 'success');
        $response->assertJsonPath('data.service', 'dth');

        $anb = (float) $response->json('data.anb_amount');
        $this->assertGreaterThan(0, $anb);
        $this->assertEqualsWithDelta(100.0 - $anb, $this->balance(), 1e-8);

        $order = Recharge::where('order_id', 'up-dth-ok-1')->firstOrFail();
        $this->assertSame('dth', $order->service);
        $this->assertSame('0', $order->circle_code);

        $txn = WalletTransaction::firstOrFail();
        $this->assertStringStartsWith('DTH recharge 1234567890', $txn->description);

        Http::assertSent(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return ($query['operatorcode'] ?? null) === 'TTV'
                && ($query['number'] ?? null) === '1234567890'
                && ($query['circlecode'] ?? null) === '0';
        });
    }

    public function test_dth_failed_does_not_deduct_anb(): void
    {
        $this->fakeProvider(['success' => false, 'status' => 'Failure', 'message' => 'Invalid customer ID']);
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/dth', $this->payload('up-dth-fail-1'));

        $response->assertStatus(200);
        $response->assertJsonPath('data.status', 'failed');
        $this->assertEqualsWithDelta(100.0, $this->balance(), 1e-8);
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_dth_pending_status_is_finalised_later(): void
    {
        $this->fakeProvider(['success' => 'Pending', 'status' => 'Pending']);
        Sanctum::actingAs($this->user);

        $create = $this->postJson('/api/dth', $this->payload('up-dth-later-1'));
        $create->assertStatus(202);
        $create->assertJsonPath('data.status', 'pending');
        $anb = (float) $create->json('data.anb_amount');
        $this->assertEqualsWithDelta(100.0, $this->balance(), 1e-8);

        $this->fakeProvider(['success' => true, 'status' => 'Success', 'txid' => 'DTH124']);
        $status = $this->getJson('/api/dth/up-dth-later-1/status');

        $status->assertStatus(200);
        $status->assertJsonPath('data.status', 'success');
        $this->assertEqualsWithDelta(100.0 - $anb, $this->balance(), 1e-8);
        $this->assertSame(1, WalletTransaction::count());
    }

    public function test_dth_rejects_unknown_operator(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/dth', [
            ...$this->payload('up-dth-bad-1'),
            'operator_code' => 'UNKNOWN',
        ]);

        $response->assertStatus(422);
        $this->assertSame(0, Recharge::count());
    }

    public function test_mobile_recharge_still_works(): void
    {
        $this->fakeProvider(['success' => true, 'status' => 'Success', 'txid' => 'MOB123']);
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/recharge', [
            'order_id' => 'up-mob-ok-1',
            'number' => '9876543210',
            'circle_code' => 'MP',
            'operator_code' => 'A',
            'amount' => 22,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.status', 'success');
        $this->assertSame('mobile', Recharge::firstOrFail()->service);
    }
}
