<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\WebsiteSetting;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class VerificationController extends Controller
{
    /**
     * Cache-busting headers so single-use verification responses are never cached.
     */
    protected function noCacheHeaders(): array
    {
        return [
            'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];
    }

    /**
     * Handle the single-use verification token link without requiring admin authentication.
     */
    public function verify(Request $request, string $token): SymfonyResponse
    {
        // Do not consume single-use verification tokens on link-preview HEAD requests
        if ($request->isMethod('HEAD')) {
            return response('', 200, $this->noCacheHeaders());
        }

        $employee = Employee::where('verification_token', $token)->first();

        $settings = WebsiteSetting::current();
        $clientIp = $request->ip();

        if (! $employee) {
            $response = Inertia::render('employee/verify-result', [
                'status' => 'invalid',
                'message' => 'This verification link is invalid or has already been used. Please ask your administrator for a new link.',
                'clientIp' => $clientIp,
                'brandname' => $settings->brandname ?? config('app.name'),
                'logo' => $settings->logo,
            ])->toResponse($request);
            foreach ($this->noCacheHeaders() as $key => $value) {
                $response->headers->set($key, $value);
            }
            return $response;
        }

        if ($employee->verification_expires_at && Carbon::now()->isAfter($employee->verification_expires_at)) {
            $response = Inertia::render('employee/verify-result', [
                'status' => 'expired',
                'message' => 'This verification link has expired. Please request a new verification link from your administrator.',
                'clientIp' => $clientIp,
                'brandname' => $settings->brandname ?? config('app.name'),
                'logo' => $settings->logo,
            ])->toResponse($request);
            foreach ($this->noCacheHeaders() as $key => $value) {
                $response->headers->set($key, $value);
            }
            return $response;
        }

        // Generate high-entropy raw device token
        $rawDeviceToken = Str::random(64);
        $deviceTokenHash = hash('sha256', $rawDeviceToken);
        $expiresAt = Carbon::now()->addMonth();

        // Bind device to employee, set status to 1 (active), expire in 1 month, clear verification token
        $employee->update([
            'status' => 1,
            'device_token_hash' => $deviceTokenHash,
            'device_token_expires_at' => $expiresAt,
            'verification_token' => null,
            'verification_expires_at' => null,
        ]);

        $employee->load(['outlet', 'admin']);

        $storeId = $employee->admin?->store_id ?? $employee->admin?->uid ?? '';
        $storeName = $employee->admin?->name ?? 'Store';

        $deviceCookie = cookie(
            'device_token',
            $rawDeviceToken,
            60 * 24 * 365,
            '/',
            config('session.domain'),
            config('session.secure'),
            true,
            false,
            config('session.same_site', 'lax')
        );

        $response = Inertia::render('employee/verify-result', [
            'status' => 'success',
            'raw_token' => $rawDeviceToken,
            'clientIp' => $clientIp,
            'store_id' => $storeId,
            'store_name' => $storeName,
            'outlet_uid' => $employee->outlet?->uid ?? '',
            'outlet' => $employee->outlet ? [
                'id' => $employee->outlet->id,
                'uid' => $employee->outlet->uid,
                'name' => $employee->outlet->name,
            ] : null,
            'employee' => [
                'name' => $employee->name,
                'uid' => $employee->uid,
                'role' => $employee->role,
            ],
            'expires_at' => $expiresAt->toFormattedDateString(),
            'brandname' => $settings->brandname ?? config('app.name'),
            'logo' => $settings->logo,
        ]);
        $response = $response->toResponse($request);
        $response->headers->setCookie($deviceCookie);
        foreach ($this->noCacheHeaders() as $key => $value) {
            $response->headers->set($key, $value);
        }
        return $response;
    }
}
