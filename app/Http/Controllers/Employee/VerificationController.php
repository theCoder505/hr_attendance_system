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
    protected function noCacheHeaders(): array
    {
        return [
            'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];
    }

    protected function withNoCache(SymfonyResponse $response): SymfonyResponse
    {
        foreach ($this->noCacheHeaders() as $key => $value) {
            $response->headers->set($key, $value);
        }

        return $response;
    }

    protected function safeSettings(): ?WebsiteSetting
    {
        try {
            return WebsiteSetting::current();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    protected function errorResponse(Request $request, string $status, string $message, ?WebsiteSetting $settings): SymfonyResponse
    {
        $response = Inertia::render('employee/verify-result', [
            'status' => $status,
            'message' => $message,
            'clientIp' => $request->ip(),
            'brandname' => $settings?->brandname ?? config('app.name'),
            'logo' => $settings?->logo,
        ])->toResponse($request);

        return $this->withNoCache($response);
    }

    protected function findValidEmployeeOrError(Request $request, string $token, ?WebsiteSetting $settings): Employee|SymfonyResponse
    {
        $employee = Employee::with(['outlet', 'admin'])
            ->where('verification_token', $token)
            ->first();

        if (! $employee) {
            return $this->errorResponse(
                $request,
                'invalid',
                'This verification link is Invalid. Please ask your administrator for a new link.',
                $settings
            );
        }

        if ($employee->verification_expires_at
            && Carbon::now()->greaterThan(Carbon::parse($employee->verification_expires_at))) {
            return $this->errorResponse(
                $request,
                'expired',
                'This verification link has expired. Please request a new verification link from your administrator.',
                $settings
            );
        }

        return $employee;
    }

    public function show(Request $request, string $token)
    {
        // Do not consume single-use verification tokens on link-preview HEAD/GET requests
        if ($request->isMethod('HEAD')) {
            return response('', 200, $this->noCacheHeaders());
        }

        $settings = $this->safeSettings();
        $employeeOrError = $this->findValidEmployeeOrError($request, $token, $settings);

        if ($employeeOrError instanceof SymfonyResponse) {
            return $employeeOrError;
        }

        $employee = $employeeOrError;

        $response = Inertia::render('employee/verify-result', [
            'status' => 'pending',
            'token' => $token,
            'clientIp' => $request->ip(),
            'store_name' => $employee->admin?->name ?? 'Store',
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
            'brandname' => $settings?->brandname ?? config('app.name'),
            'logo' => $settings?->logo,
        ])->toResponse($request);

        return $this->withNoCache($response);
    }

    public function verify(Request $request, string $token)
    {
        $settings = $this->safeSettings();
        $employeeOrError = $this->findValidEmployeeOrError($request, $token, $settings);

        if ($employeeOrError instanceof SymfonyResponse) {
            return $employeeOrError;
        }

        $employee = $employeeOrError;

        // Generate high-entropy raw device token
        $rawDeviceToken = Str::random(64);
        $deviceTokenHash = hash('sha256', $rawDeviceToken);
        $expiresAt = Carbon::now()->addMonth();

        $consumed = Employee::where('id', $employee->id)
            ->where('verification_token', $token)
            ->update([
                'status' => 1,
                'device_token_hash' => $deviceTokenHash,
                'device_token_expires_at' => $expiresAt,
                'verification_token' => null,
                'verification_expires_at' => null,
            ]);

        if ($consumed !== 1) {
            return $this->errorResponse(
                $request,
                'invalid',
                'This verification link is Invalid. Please ask your administrator for a new link.',
                $settings
            );
        }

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
            'clientIp' => $request->ip(),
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
            'brandname' => $settings?->brandname ?? config('app.name'),
            'logo' => $settings?->logo,
        ])->toResponse($request);

        $response->headers->setCookie($deviceCookie);

        return $this->withNoCache($response);
    }
}