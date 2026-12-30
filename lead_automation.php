<?php

function lead_automation_settings(mysqli $conn): array
{
    $result = $conn->query(
        "SELECT max_active_leads, duplicate_check_enabled
         FROM lead_automation_settings
         WHERE id = 1"
    );
    $settings = $result->fetch_assoc();
    $result->free();

    if (!$settings) {
        throw new RuntimeException("Lead automation settings are missing. Run lead_automation_migration.sql.");
    }

    return [
        "max_active_leads" => (int) $settings["max_active_leads"],
        "duplicate_check_enabled" => (int) $settings["duplicate_check_enabled"] === 1,
    ];
}

function lead_automation_is_enabled(mysqli $conn): bool
{
    $result = $conn->query("SELECT is_enabled FROM lead_automation_control WHERE id = 1");
    $control = $result->fetch_assoc();
    $result->free();
    if (!$control) {
        throw new RuntimeException("Lead automation control is missing. Run lead_automation_migration.sql.");
    }

    return (int) $control["is_enabled"] === 1;
}

function lead_automation_process_queue_if_enabled(
    mysqli $conn,
    ?int $actorId = null,
    string $actorName = "Lead Automation"
): ?array {
    try {
        if (!lead_automation_is_enabled($conn)) {
            return null;
        }

        return lead_automation_run_queue($conn, $actorId, $actorName);
    } catch (mysqli_sql_exception | RuntimeException $error) {
        error_log("Automatic lead assignment failed: " . $error->getMessage());
        return null;
    }
}

function lead_automation_agents(mysqli $conn): array
{
    $result = $conn->query(
        "SELECT s.id, s.name, COALESCE(a.is_available, 1) AS is_available
         FROM signup s
         LEFT JOIN lead_automation_agent_status a ON a.employee_id = s.id
         WHERE s.role = 'user' AND s.is_verified = 1
         ORDER BY s.name, s.id"
    );
    $agents = $result->fetch_all(MYSQLI_ASSOC);
    $result->free();

    foreach ($agents as &$agent) {
        $agent["id"] = (int) $agent["id"];
        $agent["is_available"] = (int) $agent["is_available"] === 1;
    }
    unset($agent);

    return $agents;
}

function lead_automation_active_loads(mysqli $conn): array
{
    $result = $conn->query(
        "SELECT assigned_to, COUNT(*) AS active_count
         FROM leads
         WHERE assigned_to IS NOT NULL
           AND status NOT IN ('Converted', 'Lost')
         GROUP BY assigned_to"
    );
    $loads = [];
    foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
        $loads[(int) $row["assigned_to"]] = (int) $row["active_count"];
    }
    $result->free();

    return $loads;
}

function lead_automation_log(mysqli $conn, int $leadId, ?int $actorId, string $eventType, string $detail): void
{
    $statement = $conn->prepare(
        "INSERT INTO lead_automation_logs (lead_id, actor_id, event_type, detail)
         VALUES (?, ?, ?, ?)"
    );
    $statement->bind_param("iiss", $leadId, $actorId, $eventType, $detail);
    $statement->execute();
    $statement->close();
}

function lead_automation_interest_words(string $interest): array
{
    $interest = function_exists("mb_strtolower")
        ? mb_strtolower($interest, "UTF-8")
        : strtolower($interest);
    $normalized = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $interest);
    if (!is_string($normalized)) {
        return [];
    }

    $words = preg_split('/\s+/u', trim($normalized), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($words)) {
        return [];
    }

    return array_values(array_unique($words));
}

function lead_automation_find_duplicate(mysqli $conn, int $leadId, string $interest): ?array
{
    $words = lead_automation_interest_words($interest);
    if (!$words) {
        return null;
    }

    $statement = $conn->prepare(
        "SELECT id, interest
         FROM leads
         WHERE id <> ?
         ORDER BY id DESC
         LIMIT 100"
    );
    $statement->bind_param("i", $leadId);
    $statement->execute();
    $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();

    $wordSet = array_fill_keys($words, true);
    $bestMatch = null;
    foreach ($rows as $row) {
        $otherWords = lead_automation_interest_words((string) $row["interest"]);
        if (!$otherWords) {
            continue;
        }

        $overlap = count(array_intersect_key($wordSet, array_fill_keys($otherWords, true)));
        $score = $overlap / max(count($words), count($otherWords));
        if ($score >= 0.7 && ($bestMatch === null || $score > $bestMatch["score"])) {
            $bestMatch = [
                "lead_id" => (int) $row["id"],
                "score" => $score,
            ];
        }
    }

    return $bestMatch;
}

function lead_automation_run_queue(mysqli $conn, ?int $actorId, string $actorName): array
{
    $assignments = [];
    $duplicateCount = 0;
    $remainingCount = 0;
    $conn->begin_transaction();

    try {
        $controlResult = $conn->query(
            "SELECT is_enabled
             FROM lead_automation_control
             WHERE id = 1
             FOR UPDATE"
        );
        $control = $controlResult->fetch_assoc();
        $controlResult->free();
        if (!$control) {
            throw new RuntimeException("Lead automation control is missing. Run lead_automation_migration.sql.");
        }
        if ((int) $control["is_enabled"] !== 1) {
            $remainingResult = $conn->query(
                "SELECT COUNT(*) AS remaining_count
                 FROM leads
                 WHERE assigned_to IS NULL
                   AND source IN ('Website', 'Ads')
                   AND status NOT IN ('Converted', 'Lost')"
            );
            $remainingCount = (int) $remainingResult->fetch_assoc()["remaining_count"];
            $remainingResult->free();
            $conn->commit();

            return [
                "assigned_count" => 0,
                "duplicate_count" => 0,
                "remaining_count" => $remainingCount,
                "automation_enabled" => false,
            ];
        }

        $settingsResult = $conn->query(
            "SELECT max_active_leads, duplicate_check_enabled
             FROM lead_automation_settings
             WHERE id = 1
             FOR UPDATE"
        );
        $settings = $settingsResult->fetch_assoc();
        $settingsResult->free();
        if (!$settings) {
            throw new RuntimeException("Lead automation settings are missing. Run lead_automation_migration.sql.");
        }

        $maxActiveLeads = max(1, (int) $settings["max_active_leads"]);
        $duplicateCheckEnabled = (int) $settings["duplicate_check_enabled"] === 1;
        $agents = lead_automation_agents($conn);
        $loads = lead_automation_active_loads($conn);

        do {
            $queueResult = $conn->query(
                "SELECT id, name, email, phone, company, interest, details, source, temperature,
                        status, follow_up_at, created_at
                 FROM leads
                 WHERE assigned_to IS NULL
                   AND source IN ('Website', 'Ads')
                   AND status NOT IN ('Converted', 'Lost')
                 ORDER BY id ASC
                 LIMIT 100
                 FOR UPDATE"
            );
            $queuedLeads = $queueResult->fetch_all(MYSQLI_ASSOC);
            $queueResult->free();
            if (!$queuedLeads) {
                break;
            }

            $capacityRemains = true;
            foreach ($queuedLeads as $lead) {
                $availableAgent = null;
                foreach ($agents as $agent) {
                    $load = $loads[$agent["id"]] ?? 0;
                    if ($agent["is_available"] && $load < $maxActiveLeads) {
                        if ($availableAgent === null || $load < ($loads[$availableAgent["id"]] ?? 0)) {
                            $availableAgent = $agent;
                        }
                    }
                }

                if ($availableAgent === null) {
                    $capacityRemains = false;
                    break;
                }

                $leadId = (int) $lead["id"];
                $duplicate = null;
                if ($duplicateCheckEnabled) {
                    $duplicate = lead_automation_find_duplicate($conn, $leadId, (string) $lead["interest"]);
                    if ($duplicate !== null) {
                        lead_automation_log(
                            $conn,
                            $leadId,
                            $actorId,
                            "duplicate_flagged",
                            "Possible duplicate of lead #{$duplicate["lead_id"]}; interest similarity " .
                            number_format($duplicate["score"] * 100, 0) . "%."
                        );
                        $duplicateCount++;
                    }
                }

                $employeeId = $availableAgent["id"];
                $update = $conn->prepare(
                    "UPDATE leads
                     SET assigned_to = ?
                     WHERE id = ? AND assigned_to IS NULL"
                );
                $update->bind_param("ii", $employeeId, $leadId);
                $update->execute();
                $updated = $update->affected_rows === 1;
                $update->close();
                if (!$updated) {
                    continue;
                }

                $event = $conn->prepare(
                    "INSERT INTO lead_assignment_events (lead_id, employee_id) VALUES (?, ?)"
                );
                $event->bind_param("ii", $leadId, $employeeId);
                $event->execute();
                $event->close();

                lead_automation_log(
                    $conn,
                    $leadId,
                    $actorId,
                    "assigned",
                    "Assigned to {$availableAgent["name"]} (employee #{$employeeId})."
                );

                $loads[$employeeId] = ($loads[$employeeId] ?? 0) + 1;
                $lead["id"] = $leadId;
                $assignments[] = [
                    "lead" => $lead,
                    "employee_id" => $employeeId,
                    "employee_name" => (string) $availableAgent["name"],
                    "duplicate" => $duplicate,
                ];
            }
        } while (count($queuedLeads) === 100 && $capacityRemains);

        $remainingResult = $conn->query(
            "SELECT COUNT(*) AS remaining_count
             FROM leads
             WHERE assigned_to IS NULL
               AND source IN ('Website', 'Ads')
               AND status NOT IN ('Converted', 'Lost')"
        );
        $remainingCount = (int) $remainingResult->fetch_assoc()["remaining_count"];
        $remainingResult->free();

        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }

    foreach ($assignments as $assignment) {
        $lead = $assignment["lead"];
        $employeeName = $assignment["employee_name"];
        customer_sync_lead_update(
            $conn,
            (int) $lead["id"],
            "Agent {$employeeName} has been assigned to your inquiry. You can now chat directly from your dashboard."
        );
        lead_notify_employee_assigned($conn, (int) $assignment["employee_id"], $lead, $actorName);
        customer_notify_agent_assigned($lead, $employeeName);
    }

    return [
        "assigned_count" => count($assignments),
        "duplicate_count" => $duplicateCount,
        "remaining_count" => $remainingCount,
        "automation_enabled" => true,
    ];
}
