<?php
/**
 * inventory_handler.php — nagre-record ng stock movement (action=record_movement).
 */
    include 'admin-config.php';
    requireAdmin();

    header('Content-Type: application/json; charset=utf-8');

    // Para mag-throw ng exception ang lahat ng database errors
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    const MOVE_TYPES = [

        'stock_in',
        'stock_out',
        'damaged',
        'restock',
        'adjustment',

    ];

    /* ───────────────────────── helpers ───────────────────────── */
    function respond(bool $success, string $message, array $extra = []): void {

        echo json_encode(array_merge([

            'success' => $success,
            'message' => $message,

        ], $extra), JSON_INVALID_UTF8_SUBSTITUTE);

        exit();

    }

    /** Buong numero lang (0 pataas) ang tinatanggap, null kapag mali ang input */
    function wholeNumber($value): ?int {

        $value = trim((string)$value);

        if (!ctype_digit($value) || strlen($value) > 7)

            return null;

        return (int)$value;

    }

    function logMovement(mysqli $conn, int $productId, string $type, int $qty, int $prev, int $new, ?string $reason, ?int $adminId): void {

        $stmt = $conn->prepare(

            "INSERT INTO inventory_movements (product_id, type, quantity, previous_stock, new_stock, reason, admin_id)
             VALUES (?,?,?,?,?,?,?)"

        );

        $stmt->bind_param('isiiisi', $productId, $type, $qty, $prev, $new, $reason, $adminId);
        $stmt->execute();

    }

    /* ───────────────────────── requests ───────────────────────── */
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'record_movement')

        respond(false, 'Unknown action.');

    $adminId   = (int)($_SESSION['admin']['id'] ?? 0) ?: null;
    $productId = (int)($_POST['product_id'] ?? 0);
    $type      = (string)($_POST['type'] ?? '');
    $reason    = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255);

    if ($productId <= 0 || !in_array($type, MOVE_TYPES, true))

        respond(false, 'Invalid product or movement type.');

    $isAdjust = $type === 'adjustment';
    $input    = wholeNumber($_POST[$isAdjust ? 'new_stock' : 'quantity'] ?? '');

    if ($isAdjust && $input === null)

        respond(false, 'Please enter a valid stock count.');

    if ($isAdjust && $reason === '')

        respond(false, 'A reason is required for manual adjustments.');

    if (!$isAdjust && ($input === null || $input <= 0))

        respond(false, 'Please enter a quantity greater than zero.');

    try {

        // Transaction: sabay mase-save ang stock at history, o wala sa dalawa
        $conn->begin_transaction();

        // FOR UPDATE: naka-lock ang product para hindi magsabay ang dalawang admin
        $stmt = $conn->prepare("SELECT stock, name FROM products WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $productId);
        $stmt->execute();

        $product = $stmt->get_result()->fetch_assoc();

        if (!$product)

            throw new InvalidArgumentException('Product not found.');

        $prevStock = (int)$product['stock'];

        if ($isAdjust) {

            // Eksaktong bilang mula sa physical count
            $newStock = $input;

        } elseif ($type === 'stock_in' || $type === 'restock') {

            $newStock = $prevStock + $input;

        } else { // stock_out, damaged

            if ($input > $prevStock)

                throw new InvalidArgumentException("Only $prevStock unit(s) currently in stock — cannot remove $input.");

            $newStock = $prevStock - $input;

        }

        $qty = $newStock - $prevStock; // signed: negative kapag nabawasan

        $stmt = $conn->prepare("UPDATE products SET stock = ? WHERE id = ?");
        $stmt->bind_param('ii', $newStock, $productId);
        $stmt->execute();

        logMovement($conn, $productId, $type, $qty, $prevStock, $newStock, $reason !== '' ? $reason : null, $adminId);

        $conn->commit();

    } catch (InvalidArgumentException $e) {

        $conn->rollback();
        respond(false, $e->getMessage());

    } catch (Throwable $e) {

        $conn->rollback();
        error_log('inventory_handler: ' . $e->getMessage());
        respond(false, 'Database error. Hindi na-save ang movement.');

    }

    // Walang htmlspecialchars dito dahil may esc() na sa admin-inventory.php
    respond(true, $product['name'] . ' updated: ' . $prevStock . ' → ' . $newStock, [

        'new_stock' => $newStock,
        'product_id' => $productId,

    ]);