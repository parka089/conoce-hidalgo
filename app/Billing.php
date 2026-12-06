<?php

namespace App;

class Billing
{
    public static function publicSubscriptionCondition(string $businessAlias): string
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $businessAlias)) {
            throw new \InvalidArgumentException('El alias de negocio no es válido.');
        }

        return "EXISTS (
            SELECT 1 FROM subscriptions current_subscription
            WHERE current_subscription.business_id = {$businessAlias}.id
                AND current_subscription.status = 'activa'
                AND (current_subscription.end_date IS NULL OR current_subscription.end_date > NOW())
        )";
    }

}