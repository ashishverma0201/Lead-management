<?php
const CUSTOMER_QUERY_ACTIVE_LIMIT = 3;

/**
 * Counts active CRM leads for a customer.
 * Pass a customer ID inside a transaction to lock the verified account row.
 *
 * @return array{verified: bool, active_count: int}
 */
function customer_query_limits(mysqli $conn, string $email, ?int $customerId = null): array
{
    if ($customerId !== null) {
        $customerStatement = $conn->prepare(
            "SELECT customer_id
             FROM customers
             WHERE customer_id = ? AND email_verified_at IS NOT NULL
             FOR UPDATE"
        );
        $customerStatement->bind_param("i", $customerId);
        $customerStatement->execute();
        $verified = $customerStatement->get_result()->num_rows === 1;
        $customerStatement->close();
        if (!$verified) {
            return ["verified" => false, "active_count" => 0];
        }
    }

    $limitStatement = $conn->prepare(
        "SELECT COUNT(*) AS active_count
         FROM leads
         WHERE LOWER(email) = LOWER(?)
           AND status NOT IN ('Converted', 'Lost')"
    );
    $limitStatement->bind_param("s", $email);
    $limitStatement->execute();
    $counts = $limitStatement->get_result()->fetch_assoc();
    $limitStatement->close();

    return [
        "verified" => true,
        "active_count" => (int) ($counts["active_count"] ?? 0),
    ];
}

/**
 * @param array{verified: bool, active_count: int} $limits
 */
function customer_query_limit_message(array $limits): string
{
    if (!$limits["verified"]) {
        return "Verify your customer email and sign in before submitting an inquiry.";
    }

    if ($limits["active_count"] >= CUSTOMER_QUERY_ACTIVE_LIMIT) {
        return "You already have " . CUSTOMER_QUERY_ACTIVE_LIMIT . " active inquiries. When one is marked Completed or Lost, you can submit one new inquiry.";
    }

    return "";
}
