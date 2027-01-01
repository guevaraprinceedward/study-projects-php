<?php
/**
 * Binubuo ang bagong reservation-menu.php gamit ang disenyo ng menu.php.
 * Ilagay sa folder ng project, patakbuhin nang isang beses, tapos burahin.
 * Hindi binabago ang menu.php. Ang product cards ay kinokopya nang buo.
 */
if (PHP_SAPI !== 'cli' && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'])) exit('Local only.');
header('Content-Type: text/plain; charset=utf-8');

$target = __DIR__ . '/reservation-menu.php';
$backup = __DIR__ . '/reservation-menu.backup.php';
if (!file_exists($backup) && !copy($target, $backup)) exit('Hindi makagawa ng backup.');

$m = str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/menu.php'));
$r = str_replace("\r\n", "\n", file_get_contents($backup));   // laging sa original galing

function pos($s, $needle, $from = 0) {
    $p = strpos($s, $needle, $from);
    if ($p === false) exit("Walang nakitang: $needle\nHindi binago ang reservation-menu.php.");
    return $p;
}
function cut($s, $a, $b = null) {
    $start = pos($s, $a);
    return $b === null ? substr($s, $start) : substr($s, $start, pos($s, $b, $start) - $start);
}
function swap($s, array $pairs) {
    foreach ($pairs as $old => $new) { pos($s, $old); $s = str_replace($old, $new, $s); }
    return $s;
}

// 1) PHP logic ng reservation + head at CSS ng menu.php
$out  = substr($r, 0, pos($r, '<!DOCTYPE html>'));
$out .= swap(cut($m, '<!DOCTYPE html>', '</style>'), ['Order Now — SIPPERÉ Café' => 'Reserve — SIPPERÉ Café']);
$out .= cut($r, '/* Package combo highlight */', '/* ══ PAGINATION');
$out .= <<<'CSS'
.mode-note{position:relative;z-index:1;max-width:1176px;margin:30px auto 0;padding:0 32px}
.mode-note-inner{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:16px 22px;border:1px solid #5d4a1d;border-radius:6px;background:#12100b;font-size:13px;line-height:1.7;color:#a89d80}
.mode-note strong{color:var(--gold);font-weight:500}
.mode-link{color:var(--gold);text-decoration:none;border-bottom:1px solid var(--gold-dim)}
@media(max-width:640px){.mode-note{padding:0 16px;margin-top:22px}}

CSS;

// 2) Top strip, header at cart panel
$out .= swap(cut($m, '</style>', '<section class="mhead">'), [
    'Laguna<i></i>Manila<i class="ts-x"></i><span class="ts-x">Anno MMXXVI</span>'
        => '<?= ucfirst($branch) ?> Branch<i></i>Reservations<i class="ts-x"></i><span class="ts-x">Pay now or pay later</span>',
    '<a href="my-reservations.php">My Reservations</a>'
        => '<a href="my-reservations.php">My Reservations</a><a href="reservation-orders.php">Reservation Orders</a>',
    '>Your Cart</h2>' => '>Reservation Cart</h2>',
    '<a href="cart.php" class="cp-btn solid"' => '<a href="reservation-cart.php" class="cp-btn solid"',
    'View Cart &amp; Checkout' => 'View Reservation Cart',
]);

// 3) Page head (temple frame) + paalala + filter
$out .= swap(cut($m, '<section class="mhead">', '<div class="catalog"'), [
    '<li aria-current="page">Menu</li>' => '<li aria-current="page">Reservation Menu</li>',
    '<li><a href="cart.php">Checkout</a></li>' => '<li><a href="reservation-cart.php">Reservation Cart</a></li>',
    '>Order Now</div>' => '>Reservation</div>',
    'Our <em>Menu</em>' => 'Reserve Your <em>Order</em>',
    'Carefully crafted dishes made with the finest ingredients.<br> Pick your size and how you like it, then add it to your cart.'
        => 'Pick your size and how you like it, then choose your arrival date and time.<br> You can pay now or pay later.',
]);
$out .= '<div class="mode-note"><div class="mode-note-inner"><span><strong>Reservation mode.</strong> One reservation is for one branch. Add items, then set your date and time in the reservation cart.</span><a href="menu.php" class="mode-link">Want it served now? Go to the serve menu</a></div></div>' . "\n\n";
$out .= cut($m, '<div class="catalog"', '<main class="menu-section">');

// 4) Product cards: galing sa reservation menu, hindi ginalaw
$out .= swap(cut($r, '<main class="menu-section">', '</main>'), ['<h2>The Selection</h2>' => '<h2 id="shTitle">The Selection</h2>']);
$out .= '    <div class="empty-state empty-cat" id="emptyCat" hidden><h3>Nothing here yet.</h3><p>Try another category.</p></div>' . "\n</main>\n\n";

// 5) Pagination, toast, footer, modal
$out .= swap(cut($m, '<div class="pagination-wrap"', '<!-- Customization modal'), ['>Added to cart!</span>' => '>Added to your reservation!</span>']);
$out .= cut($r, '<!-- Customization modal', '<script>');

// 6) Scripts
$out .= swap(cut($m, '<script>', '// "+ Add"'), [
    'cart_handler.php?count=1' => 'reservation_handler.php?action=count',
    'Start an order now, or reserve ahead for a date that works for you.' => 'Add items to start your reservation.',
    'Review your picks and check out when you are ready.' => 'Set your date and time in the reservation cart.',
]);
$out .= cut($r, '// "Reserve" -> customization');

file_put_contents($target, $out);
echo "Tapos na. Backup: reservation-menu.backup.php\nBurahin na ang upgrade-reservation.php.";