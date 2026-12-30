<?php

namespace Maya\Auth\Contracts;

interface JwksServiceInterface
{
    /**
     * Devuelve la clave pública RSA en formato PEM correspondiente al kid.
     *
     * @throws \Maya\Auth\Exceptions\InvalidTokenException si Keycloak no tiene ese kid (401); cualquier
     *                                                     otra excepción se trata como avería (503)
     */
    public function getPublicKey(string $kid): string;

    /**
     * Invalida la caché local de JWKS. Llamar tras una rotación de claves en Keycloak.
     */
    public function invalidateCache(): void;
}
