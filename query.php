<?php
require_once __DIR__ . "/security_headers.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/rate_limit.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/lead_mailer.php";
require_once __DIR__ . "/lead_automation.php";
require_once __DIR__ . "/customer_query_limits.php";

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = !empty($_SERVER["HTTPS"]) && strtolower($_SERVER["HTTPS"]) !== "off";
    session_set_cookie_params([
        "lifetime" => 0,
        "path" => "/",
        "secure" => $isHttps,
        "httponly" => true,
        "samesite" => "Lax",
    ]);
    session_start();
}

function query_value(string $field): string
{
    if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
        return "";
    }

    return trim($_POST[$field]);
}

$saved = false;
$name = "";
$message = "";
$customerSubmission = false;
$customerEmailRequiresLogin = false;
$customerAccessDenied = false;

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    $message = "Please use the inquiry form to send your details.";
} else {
    csrf_require_same_origin();
    $name = query_value("name");
    $email = query_value("email");
    $phone = query_value("phone");
    $company = query_value("company");
    $interest = query_value("interest");
    $details = query_value("details");
    $source = query_value("source");
    if (!in_array($source, ["Website", "Ads"], true)) {
        $source = "Website";
    }

    $allowedInterests = [
        "Web design & development",
        "Digital marketing",
        "Software maintenance",
        "Search engine optimization",
        "Web applications",
        "Software solutions",
        "Mobile apps",
        "Something else",
    ];

    $conn = null;
    try {
        $conn = db_connect();
        $customerIdForQuota = null;
        $hasCustomerSession =
            isset($_SESSION["customer_id"]) &&
            is_int($_SESSION["customer_id"]) &&
            $_SESSION["customer_id"] > 0 &&
            ($_SESSION["role"] ?? null) === "customer";

        if (
            $hasCustomerSession &&
            isset($_SESSION["last_activity"]) &&
            is_int($_SESSION["last_activity"]) &&
            time() - $_SESSION["last_activity"] > 900
        ) {
            http_response_code(403);
            $customerAccessDenied = true;
            $customerEmailRequiresLogin = true;
            $message = "Your customer session expired. Please sign in again.";
        } elseif ($hasCustomerSession) {
            $customerStatement = $conn->prepare(
                "SELECT customer_id, full_name, email, email_verified_at
                 FROM customers
                 WHERE customer_id = ?
                 LIMIT 1"
            );
            $sessionCustomerId = $_SESSION["customer_id"];
            $customerStatement->bind_param("i", $sessionCustomerId);
            $customerStatement->execute();
            $customerAccount = $customerStatement->get_result()->fetch_assoc();
            $customerStatement->close();

            if (!$customerAccount || $customerAccount["email_verified_at"] === null) {
                http_response_code(403);
                $customerAccessDenied = true;
                $message = "Verify your customer email and sign in before submitting an inquiry.";
            } else {
                $customerIdForQuota = (int) $customerAccount["customer_id"];
                $name = mb_substr((string) $customerAccount["full_name"], 0, 100, "UTF-8");
                $email = (string) $customerAccount["email"];
                $_SESSION["last_activity"] = time();
                $customerSubmission = true;
            }
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $accountStatement = $conn->prepare(
                "SELECT customer_id
                 FROM customers
                 WHERE LOWER(email) = LOWER(?)
                 LIMIT 1"
            );
            $accountStatement->bind_param("s", $email);
            $accountStatement->execute();
            $registeredCustomer = $accountStatement->get_result()->fetch_assoc();
            $accountStatement->close();

            if ($registeredCustomer) {
                http_response_code(403);
                $customerAccessDenied = true;
                $customerEmailRequiresLogin = true;
                $message = "This email belongs to a customer account. Verify your email and sign in before submitting an inquiry.";
            }
        }

        $validInquiry =
            $name !== "" && mb_strlen($name, "UTF-8") <= 100 &&
            filter_var($email, FILTER_VALIDATE_EMAIL) && mb_strlen($email, "UTF-8") <= 255 &&
            mb_strlen($phone, "UTF-8") <= 30 && mb_strlen($company, "UTF-8") <= 150 &&
            in_array($interest, $allowedInterests, true) &&
            $details !== "" && mb_strlen($details, "UTF-8") <= 2000;

        if (!$customerAccessDenied && !$validInquiry) {
            http_response_code(400);
            $message = "Please check the required fields and try again.";
        } elseif (!$customerAccessDenied) {
            $retrySeconds = rate_limit_check($conn, "query", 10, 900);
            if ($retrySeconds > 0) {
                $conn->close();
                $conn = null;
                http_response_code(429);
                header("Retry-After: " . $retrySeconds);
                $message = "Too many inquiries sent from your connection. Please wait 15 minutes and try again.";
            } else {
                rate_limit_record($conn, "query");
                $leadId = 0;

                if ($customerIdForQuota !== null) {
                    $conn->begin_transaction();
                    try {
                        $limits = customer_query_limits($conn, $email, $customerIdForQuota);
                        $limitMessage = customer_query_limit_message($limits);
                        if ($limitMessage !== "") {
                            $conn->rollback();
                            http_response_code($limits["verified"] ? 429 : 403);
                            $message = $limitMessage;
                        } else {
                            $leadId = query_insert_lead($conn, $name, $email, $phone, $company, $interest, $details, $source);
                            $conn->commit();
                        }
                    } catch (mysqli_sql_exception $error) {
                        $conn->rollback();
                        throw $error;
                    }
                } else {
                    $leadId = query_insert_lead($conn, $name, $email, $phone, $company, $interest, $details, $source);
                }

                if ($leadId > 0) {
                    lead_notify_admins_new_lead($conn, [
                        "id" => $leadId,
                        "name" => $name,
                        "email" => $email,
                        "phone" => $phone,
                        "company" => $company,
                        "interest" => $interest,
                        "details" => $details,
                        "source" => $source,
                    ], $source . " inquiry form");
                    lead_automation_process_queue_if_enabled($conn);

                    $saved = true;
                    $message = "Your inquiry has been saved. We will be in touch soon.";
                }
            }
        }
    } catch (mysqli_sql_exception $error) {
        if ($conn instanceof mysqli) {
            $conn->close();
            $conn = null;
        }
        error_log("Lead submission failed: " . $error->getMessage());
        http_response_code(500);
        $message = "We could not save your inquiry right now. Please try again later.";
    }

    if ($conn instanceof mysqli) {
        $conn->close();
    }
}

function query_insert_lead(
    mysqli $conn,
    string $name,
    string $email,
    string $phone,
    string $company,
    string $interest,
    string $details,
    string $source
): int {
    $statement = $conn->prepare(
        "INSERT INTO leads (name, email, phone, company, interest, details, source)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $statement->bind_param("sssssss", $name, $email, $phone, $company, $interest, $details, $source);
    $statement->execute();
    $leadId = (int) $conn->insert_id;
    $statement->close();
    return $leadId;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $saved ? "Inquiry received" : "Inquiry not submitted" ?> | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css">
</head>
<body>
    <header>
        <nav class="nav wrap" aria-label="Main navigation">
            <a class="brand" href="index.html">Speed <span>Technolabs</span></a>
            <div class="links">
                <a href="index.html">Home</a>
                <a href="index.html#about">About</a>
                <a href="service.html">Services</a>
                <a href="products.html">Products</a>
                <a href="query.html">Send a query</a>
                <a href="contact.html">Contact</a>
                <a href="customer_login.html">Customer log in</a>
            </div>
        </nav>
    </header>

    <main>
        <section>
            <div class="wrap">
                <div class="form-card">
                    <h1>
                        <?= $saved
                            ? "Thank you, " . htmlspecialchars($name, ENT_QUOTES, "UTF-8") . "!"
                            : "Please check your inquiry" ?>
                    </h1>
                    <p><?= htmlspecialchars($message, ENT_QUOTES, "UTF-8") ?></p>
                    <?php if ($customerEmailRequiresLogin): ?>
                        <a class="button" href="customer_login.html">Customer log in</a>
                    <?php elseif ($customerSubmission): ?>
                        <a class="button" href="customer_dashboard.php">Back to dashboard</a>
                    <?php elseif (!$saved): ?>
                        <a class="button" href="query.html">Return to the form</a>
                    <?php else: ?>
                        <a class="button" href="index.html">Back to the home page</a>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <footer>
        <div class="wrap">
            <span>Speed Technolabs</span>
            <a href="contact.html">Contact us</a>
        </div>
    </footer>
</body>
</html>
