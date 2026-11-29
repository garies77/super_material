<?php

namespace App\Http\Middleware;

use App\Models\Product;
use App\Support\Reports\UtmTracker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Halaman publik yang dibuka dengan ?utm_source=…: UTM diingat di sesi untuk tautan beli berikutnya, dan kunjungannya
 * dicatat (penyebut CTR di laporan kampanye). Rute pengalihan klik dan panel admin tidak dihitung sebagai kunjungan.
 */
class TrackUtmVisits
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->tracks($request)) {
            return $next($request);
        }

        UtmTracker::remember($request);

        $response = $next($request);

        if ($response->isSuccessful() && str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            UtmTracker::recordVisit($request, $this->productId($request));
        }

        return $response;
    }

    private function tracks(Request $request): bool
    {
        return $request->isMethod('GET')
            && $request->query->has('utm_source')
            && ! $request->is('admin', 'admin/*', 'livewire*', 'go/*', 'l/*/*', 'sm-link/*', 'ad/*');
    }

    private function productId(Request $request): ?int
    {
        if (! $request->routeIs('product.show')) {
            return null;
        }

        return Product::where('slug', $request->route('slug'))->value('id');
    }
}
