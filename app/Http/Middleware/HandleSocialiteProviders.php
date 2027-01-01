<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HandleSocialiteProviders
{
    /**
     * Handle an incoming request.
     *
     * @param \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response) $next
     */
    private const ALLOWED_PROVIDERS = ['google', 'facebook', 'github', 'linkedin'];

    public function handle(Request $request, Closure $next): Response
    {
        $providers = collect(self::ALLOWED_PROVIDERS)
            ->filter(fn(string $provider) => config("services.{$provider}.enabled") === true)
            ->mapWithKeys(fn(string $provider) => [$provider => ['enabled' => true]])
            ->toArray();

        $providerConfig = config('socialite');
        $providerConfig['providers'] = $providers;

        $request->attributes->set('providersConfig', $providerConfig);

        return $next($request);
    }
}
