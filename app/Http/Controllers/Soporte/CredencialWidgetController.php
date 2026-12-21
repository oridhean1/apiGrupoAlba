<?php

namespace App\Http\Controllers\Soporte;

use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;

/**
 * R-00000759: credencial que le asegura al widget de soporte (Jiradhean) quién es el usuario.
 *
 * Es un JWT HS256 con el email de la sesión y su vencimiento, firmado con la clave de identidad
 * del proyecto en Jiradhean (JIRADHEAN_IDENTITY_SECRET en el .env). Sin clave o sin email válido,
 * token vuelve en null y el widget sigue funcionando como antes.
 */
class CredencialWidgetController extends Controller
{
    /** Más que la sesión, para que el widget no se corte antes que ella. */
    private const VIGENCIA_SEGUNDOS = 12 * 3600;

    public function __invoke()
    {
        $clave = (string) config('services.jiradhean.identity_secret');
        $email = $clave !== '' ? $this->emailDe(Auth::user()) : null;

        return response()->json(['token' => $email ? $this->firmar(trim($email), $clave) : null]);
    }

    /** Sale siempre de la sesión, nunca de un dato que mande el navegador. */
    private function emailDe($user): ?string
    {
        return $this->esEmail($user->email) ? $user->email : null;
    }

    private function esEmail($email): bool
    {
        return filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL) !== false;
    }

    private function firmar(string $email, string $clave): string
    {
        $cuerpo = $this->base64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])).'.'
            .$this->base64(json_encode(['email' => $email, 'exp' => time() + self::VIGENCIA_SEGUNDOS]));

        return $cuerpo.'.'.$this->base64(hash_hmac('sha256', $cuerpo, $clave, true));
    }

    private function base64(string $datos): string
    {
        return rtrim(strtr(base64_encode($datos), '+/', '-_'), '=');
    }
}
