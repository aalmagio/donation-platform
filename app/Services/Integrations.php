<?php

namespace App\Services;

use App\Contracts\CrmConnector;
use App\Contracts\PaymentGateway;
use App\Contracts\SupportsRecurring;
use App\Enums\PaymentMethod;
use InvalidArgumentException;

/** Trova il gateway o il CRM scelti in config/donations.php. */
class Integrations
{
    public function gateway(string $key): PaymentGateway
    {
        return $this->make('gateways', $key, PaymentGateway::class);
    }

    public function gatewayKeyFor(PaymentMethod $method): ?string
    {
        return config("donations.methods.{$method->value}") ?: null;
    }

    public function crm(string $key): CrmConnector
    {
        return $this->make('crms', $key, CrmConnector::class);
    }

    /**
     * Metodi attivi, con l'indicazione di quelli che accettano donazioni regolari.
     *
     * @return array<string, bool>
     */
    public function availableMethods(): array
    {
        $methods = [];

        foreach (PaymentMethod::cases() as $method) {
            if ($key = $this->gatewayKeyFor($method)) {
                $methods[$method->value] = $this->gateway($key) instanceof SupportsRecurring;
            }
        }

        return $methods;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return T
     */
    private function make(string $group, string $key, string $contract): object
    {
        $class = config("donations.$group")[$key] ?? null;

        if (! $class || ! is_subclass_of($class, $contract)) {
            throw new InvalidArgumentException("Integrazione [$key] non registrata in donations.$group.");
        }

        if ($key === 'fake' && app()->isProduction()) {
            throw new InvalidArgumentException('Le integrazioni finte non sono ammesse in produzione.');
        }

        return app($class);
    }
}
