USE demo;

UPDATE leads l
SET
    l.phone = COALESCE(
        NULLIF(TRIM(l.phone), ''),
        (
            SELECT c.phone
            FROM customer_inquiries i
            JOIN customers c ON c.customer_id = i.customer_id
            WHERE i.lead_id = l.id
            ORDER BY i.id ASC
            LIMIT 1
        ),
        ''
    ),
    l.company = COALESCE(
        NULLIF(TRIM(l.company), ''),
        (
            SELECT CASE
                WHEN c.account_type = 'company' THEN c.company_name
                ELSE ''
            END
            FROM customer_inquiries i
            JOIN customers c ON c.customer_id = i.customer_id
            WHERE i.lead_id = l.id
            ORDER BY i.id ASC
            LIMIT 1
        ),
        ''
    )
WHERE
    (l.phone IS NULL OR TRIM(l.phone) = '')
    OR (l.company IS NULL OR TRIM(l.company) = '');
