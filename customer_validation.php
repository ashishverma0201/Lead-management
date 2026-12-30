<?php
function customer_phone_is_valid(string $phone): bool
{
    if (
        $phone === "" ||
        strlen($phone) > 30 ||
        !preg_match('/\A\+?[0-9().\-\s]+\z/D', $phone)
    ) {
        return false;
    }

    $digits = preg_replace('/\D+/', '', $phone);
    $digitCount = strlen((string) $digits);
    return $digitCount >= 7 && $digitCount <= 15;
}
