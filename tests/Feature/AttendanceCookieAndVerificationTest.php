<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendanceCookieAndVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function createStoreEmployee(string $wifiIp = '127.0.0.1'): array
    {
        $admin = Admin::create([
            'name' => 'Cookie Test Store',
            'email' => 'cookietest@store.com',
            'password' => Hash::make('Password@123'),
            'store_id' => 'STR-COOKIE',
            'max_outlets' => 5,
            'is_lifetime_free' => true,
        ]);

        $outlet = $admin->outlets()->create([
            'name' => 'Main Branch',
            'wifi_ip' => $wifiIp,
        ]);

        $employee = $admin->employees()->create([
            'name' => 'Jane Employee',
            'phone' => '01700000001',
            'role' => 'Staff',
            'outlet_id' => $outlet->id,
            'check_in_time' => '09:00:00',
            'check_out_time' => '17:00:00',
            'working_hours' => 8.0,
            'joining_date' => now()->toDateString(),
        ]);

        return [$admin, $outlet, $employee];
    }

    public function test_head_request_on_verification_link_does_not_consume_token(): void
    {
        [, , $employee] = $this->createStoreEmployee();
        $token = $employee->verification_token;

        $this->assertGuest('admin');
        $this->assertGuest('super_admin');

        $this->head("/verify/{$token}")->assertStatus(200);

        $employee->refresh();
        $this->assertEquals(0, $employee->status);
        $this->assertSame($token, $employee->verification_token);
    }

    public function test_get_request_on_verification_link_shows_pending_page_and_does_not_consume_token(): void
    {
        [, , $employee] = $this->createStoreEmployee();
        $token = $employee->verification_token;

        $this->assertGuest('admin');
        $this->assertGuest('super_admin');

        $response = $this->get("/verify/{$token}");
        $response->assertStatus(200);
        $response->assertCookieMissing('device_token');
        $response->assertInertia(fn ($page) => $page
            ->component('employee/verify-result')
            ->where('status', 'pending')
            ->where('token', $token)
            ->missing('raw_token')
        );

        $employee->refresh();
        $this->assertEquals(0, $employee->status);
        $this->assertSame($token, $employee->verification_token);
        $this->assertNull($employee->device_token_hash);
    }

    public function test_guest_user_can_verify_and_check_in_and_out_with_cookie_without_admin_login(): void
    {
        [, , $employee] = $this->createStoreEmployee();
        $token = $employee->verification_token;

        // Ensure neither store admin nor super admin is logged in
        $this->assertGuest('admin');
        $this->assertGuest('super_admin');

        // 1a. Opening verification link (GET) renders confirmation page without consuming token
        $this->get("/verify/{$token}")
            ->assertStatus(200)
            ->assertCookieMissing('device_token');

        $employee->refresh();
        $this->assertEquals(0, $employee->status);
        $this->assertSame($token, $employee->verification_token);

        // 1b. Submitting POST verification consumes token and sets device_token cookie
        $verifyResponse = $this->post("/verify/{$token}");
        $verifyResponse->assertStatus(200);
        $verifyResponse->assertCookie('device_token');
        $verifyResponse->assertInertia(fn ($page) => $page
            ->component('employee/verify-result')
            ->where('status', 'success')
        );

        $rawDeviceToken = $verifyResponse->getCookie('device_token')?->getValue();
        $this->assertNotEmpty($rawDeviceToken);

        $employee->refresh();
        $this->assertEquals(1, $employee->status);
        $this->assertNull($employee->verification_token);
        $this->assertSame(hash('sha256', $rawDeviceToken), $employee->device_token_hash);

        // 1c. Re-submitting or opening the already-consumed token reports invalid without issuing a cookie
        $this->post("/verify/{$token}")
            ->assertStatus(200)
            ->assertCookieMissing('device_token')
            ->assertInertia(fn ($page) => $page
                ->component('employee/verify-result')
                ->where('status', 'invalid')
            );

        // 2. Public attendance page loads without admin login
        $this->get('/attendance')->assertStatus(200);

        // 3. Status endpoint works with ONLY the device_token cookie (no headers, no admin login)
        $statusResponse = $this->withCredentials()
            ->withCookie('device_token', $rawDeviceToken)
            ->getJson('/attendance/status');
        $statusResponse->assertStatus(200)
            ->assertJson([
                'success' => true,
                'canCheckIn' => true,
                'canCheckOut' => false,
            ]);

        // 4. Check-in works with ONLY the device_token cookie (no admin login)
        $checkInResponse = $this->withCookie('device_token', $rawDeviceToken)
            ->postJson('/attendance/check-in');
        $checkInResponse->assertStatus(200)
            ->assertJson(['success' => true]);
        $checkInResponse->assertCookie('device_token');

        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'date' => now()->toDateString(),
        ]);

        // 5. Status reflects checked-in state
        $this->withCookie('device_token', $rawDeviceToken)
            ->getJson('/attendance/status')
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'canCheckIn' => false,
                'canCheckOut' => true,
            ]);

        // 6. Check-out works with ONLY the device_token cookie (no admin login)
        $this->withCookie('device_token', $rawDeviceToken)
            ->postJson('/attendance/check-out')
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        // 7. History works with ONLY the device_token cookie
        $this->withCookie('device_token', $rawDeviceToken)
            ->getJson('/attendance/history')
            ->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonCount(1, 'records');

        $this->assertGuest('admin');
        $this->assertGuest('super_admin');
    }

    public function test_expired_verification_token_returns_expired_on_get_and_post(): void
    {
        [, , $employee] = $this->createStoreEmployee();
        $token = $employee->verification_token;
        $employee->update(['verification_expires_at' => now()->subMinute()]);

        $this->get("/verify/{$token}")
            ->assertStatus(200)
            ->assertCookieMissing('device_token')
            ->assertInertia(fn ($page) => $page
                ->component('employee/verify-result')
                ->where('status', 'expired')
            );

        $this->post("/verify/{$token}")
            ->assertStatus(200)
            ->assertCookieMissing('device_token')
            ->assertInertia(fn ($page) => $page
                ->component('employee/verify-result')
                ->where('status', 'expired')
            );

        $employee->refresh();
        $this->assertEquals(0, $employee->status);
        $this->assertSame($token, $employee->verification_token);
    }

    public function test_stale_header_token_falls_back_to_valid_device_cookie(): void
    {
        [, , $employee] = $this->createStoreEmployee();
        $token = $employee->verification_token;

        $verifyResponse = $this->post("/verify/{$token}");
        $rawDeviceToken = $verifyResponse->getCookie('device_token')?->getValue();

        $this->withCredentials()
            ->withCookie('device_token', $rawDeviceToken)
            ->withHeaders([
                'X-Device-Token' => 'stale-revoked-localstorage-token',
                'X-Store-Id' => 'STR-OLDSTORE',
                'X-Outlet-Uid' => 'OUT-OLDOUTLET',
            ])
            ->getJson('/attendance/status')
            ->assertStatus(200)
            ->assertJson(['success' => true]);
    }
}
