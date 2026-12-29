<?php
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/rate_limit.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/lead_mailer.php";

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

    $validInquiry =
        $name !== "" && mb_strlen($name, "UTF-8") <= 100 &&
        filter_var($email, FILTER_VALIDATE_EMAIL) && mb_strlen($email, "UTF-8") <= 255 &&
        mb_strlen($phone, "UTF-8") <= 30 && mb_strlen($company, "UTF-8") <= 150 &&
        in_array($interest, $allowedInterests, true) &&
        $details !== "" && mb_strlen($details, "UTF-8") <= 2000;

    if (!$validInquiry) {
        http_response_code(400);
        $message = "Please check the required fields and try again.";
    } else {
        try {
            $conn = db_connect();
            $retrySeconds = rate_limit_check($conn, "query", 10, 900);
            if ($retrySeconds > 0) {
                $conn->close();
                http_response_code(429);
                header("Retry-After: " . $retrySeconds);
                $message = "Too many inquiries sent from your connection. Please wait 15 minutes and try again.";
            } else {
                rate_limit_record($conn, "query");
                $statement = $conn->prepare(
                    "INSERT INTO leads (name, email, phone, company, interest, details, source)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $statement->bind_param("sssssss", $name, $email, $phone, $company, $interest, $details, $source);
                $statement->execute();
                $leadId = (int) $conn->insert_id;
                $statement->close();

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

                $conn->close();

                $saved = true;
                $message = "Your inquiry has been saved. We will be in touch soon.";
            }
        } catch (mysqli_sql_exception $error) {
            error_log("Lead submission failed: " . $error->getMessage());
            http_response_code(500);
            $message = "We could not save your inquiry right now. Please try again later.";
        }
    }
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
                <a href="login.html">Log in</a>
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
                    <?php if (!$saved): ?>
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
