<?php

namespace App\Console\Commands\Concerns;

use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Comandos de demo que llenan la base local por la API real
 * (`demo:full-cycle`, `demo:pending-collections`):
 *
 *   - {@see self::refusesOutsideLocal()}: solo en `local`/`testing`, sin
 *     `DB_URL` y con la conexión real a la base local (spec 029, B8 y N3);
 *   - {@see self::api()}: despacha `/api/admin/...` en proceso con el usuario
 *     dado (validaciones, policies y workflows reales);
 *   - {@see self::bypassThrottle()}: quita solo el limitador de peticiones.
 */
trait DrivesLocalDemo
{
    /** Hosts de la base local (servicio `pgsql` de Sail o esta máquina). */
    public const LOCAL_DATABASE_HOSTS = ['pgsql', '127.0.0.1', 'localhost'];

    /** true (y el error ya escrito) si el comando no debe correr aquí. */
    protected function refusesOutsideLocal(): bool
    {
        $name = $this->getName();

        if (! app()->environment(['local', 'testing'])) {
            $this->error("{$name} solo corre en local o testing.");

            return true;
        }

        // B8, N3: con el host de la conexión real. Con `DB_URL` no se corre:
        // la URL puede apuntar a otra base aunque `DB_HOST` diga local.
        if (filled(config('database.connections.'.config('database.default').'.url'))) {
            $this->error("{$name} no corre con DB_URL definido; use DB_HOST con la base local.");

            return true;
        }

        $host = (string) DB::connection()->getConfig('host');

        if (! in_array(strtolower($host), self::LOCAL_DATABASE_HOSTS, true)) {
            $this->error("{$name} solo corre contra la base local (host {$host}).");

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $accept  estados no 2xx que no son error
     * @return array<string, mixed>
     */
    public function api(User $user, string $method, string $uri, array $data = [], array $accept = []): array
    {
        Auth::forgetGuards();
        Auth::guard('sanctum')->setUser($user);
        Auth::setUser($user);

        $method = strtoupper($method);
        $request = Request::create('/api/admin/'.ltrim($uri, '/'), $method, $method === 'GET' ? $data : [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => (string) $this->getName(),
        ], $method === 'GET' ? null : json_encode($data));

        $response = app(HttpKernel::class)->handle($request);
        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getContent(), true) ?? [];

        if (($status < 200 || $status >= 300) && ! in_array($status, $accept, true)) {
            throw new RuntimeException("{$method} {$uri} como {$user->username} → {$status}: ".mb_substr((string) $response->getContent(), 0, 1500));
        }

        return ['_status' => $status, ...$body];
    }

    protected function bypassThrottle(): void
    {
        $passthrough = new class
        {
            public function handle($request, \Closure $next, ...$arguments)
            {
                return $next($request);
            }
        };

        app()->instance(ThrottleRequests::class, $passthrough);
        app()->instance(ThrottleRequestsWithRedis::class, $passthrough);
    }
}
