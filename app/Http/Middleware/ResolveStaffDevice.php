<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Models\MenuCategory;
use App\Support\BrandTheme;
use App\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identifies the registered phone or tablet from its device cookie and puts its tenant in context.
 * Staff screens never trust a tenant or outlet sent by the browser.
 */
class ResolveStaffDevice
{
    public function __construct(private CurrentTenant $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->cookie(config('staff.device_cookie'));

        // Lookup crosses tenants on purpose: the token is the only thing that identifies the device.
        $device = is_string($token) && $token !== ''
            ? Device::withoutTenancy()->where('token_hash', Device::hash($token))->whereNull('revoked_at')->first()
            : null;

        if (! $device) {
            $request->session()->forget('staff');

            return $request->expectsJson()
                ? response()->json(['message' => 'HP atau tablet ini belum terdaftar atau aksesnya dicabut. Hubungi back office.'], 401)
                : redirect()->route('staf.pair');
        }

        $this->tenant->set($device->tenant_id);

        if (! $device->last_seen_at || $device->last_seen_at->lt(now()->subMinutes(5))) {
            $device->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        $request->attributes->set('device', $device);
        // Outlet screens carry the outlet's brand (Obonk logo and colours), not the company behind it.
        Inertia::share('outletBrand', fn () => ['theme' => BrandTheme::for($device->outlet->brand), 'name' => $device->outlet->brand]);
        // The stations this device prints tickets for: after a page reload on any staff page, printing resumes by itself.
        Inertia::share('printing', fn () => collect($device->print_stations ?? [])
            ->map(fn (string $s) => ['key' => $s, 'label' => MenuCategory::STATION_LABELS[$s] ?? $s])->values()->all());

        return $next($request);
    }
}
