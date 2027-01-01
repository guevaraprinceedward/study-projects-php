<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include 'config.php';

$isLoggedIn = false;
if (isset($_SESSION["user"])) {
    $uid   = (int)($_SESSION["user"]["id"] ?? 0);
    $uname = $conn->real_escape_string($_SESSION["user"]["username"] ?? '');
    $chk   = $conn->query("SELECT id FROM users WHERE id = $uid AND username = '$uname' LIMIT 1");
    if ($chk && $chk->num_rows > 0) $isLoggedIn = true; else { session_unset(); session_destroy(); }
}

$conn->query("CREATE TABLE IF NOT EXISTS testimonials (
    id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, branch VARCHAR(20) DEFAULT 'laguna',
    rating TINYINT(1) DEFAULT 5, message TEXT NOT NULL, is_approved TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

$testimonials = [];
$tRes = $conn->query("SELECT id, name, branch, rating, message, created_at FROM testimonials WHERE is_approved = 1 ORDER BY created_at DESC LIMIT 50");
if ($tRes) while ($tr = $tRes->fetch_assoc()) $testimonials[] = $tr;

// [name, role, branch, avatar, date, message]
$partners = [
 ['Carlo Reyes','CEO, Reyes & Co. Catering','laguna','CR','April 2026',"SIPPERÉ Café has been our go-to coffee partner for corporate events. Their Laguna branch delivers consistently excellent quality — every espresso shot is dialed in perfectly. We've partnered with them for over a year and our clients always rave about the coffee selection."],
 ['Isabelle Tan','Owner, La Mesa Events Place','manila','IT','March 2026',"We exclusively recommend SIPPERÉ Café to all our event clients. The Manila branch team is incredibly professional — they set up coffee stations that look and taste amazing. My guests always ask where the coffee is from, and I'm proud to say it's from our trusted partners."],
 ['Miguel Santos','Director, Santos Hospitality Group','laguna','MS','March 2026',"From the Affogato to the Spanish Latte — the menu is thoughtfully curated. As a hospitality professional, I value consistency above all else, and SIPPERÉ Café delivers every single time. Their stock management and ordering system is also impressively seamless."],
 ['Patricia Lim','Founder, Bloom Flower Studio','manila','PL','February 2026',"I pop in before every big arrangement day. The Caramel Macchiato from the Manila branch is my fuel — perfectly sweet, never overpowering. It's the kind of coffee shop that feels like it was designed for people who actually care about what they drink."],
 ['Jerome dela Cruz','GM, Pinnacle Co-Working Spaces','laguna','JD','January 2026',"We partnered with SIPPERÉ Café to supply daily coffee for our 200+ co-working members. The subscription arrangement has been flawless — zero delays, premium quality, and our members love the rotating specials. Genuinely one of the best business decisions we've made."],
 ['Sophia Navarro','Head Chef, Navarro\'s Kitchen','laguna','SN','December 2025',"As someone who's worked in professional kitchens for 15 years, I have very high standards. SIPPERÉ Café's Tiramisu and Crème Brûlée match restaurant-level quality. We've been sourcing desserts from their Laguna branch for our catering arm and the feedback has been overwhelmingly positive."],
];
$totalReviews = count($testimonials) + count($partners);
// Larawan: images/testimonials/carlo-reyes.jpg kung meron; kung wala, illustrated avatar
function avatar($name, $cls = 'av') {
    $file = 'images/testimonials/' . trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') . '.jpg';
    $src = is_file(__DIR__ . '/' . $file) ? $file : 'https://api.dicebear.com/9.x/notionists/svg?backgroundColor=e8dcc0&seed=' . md5($name);
    return '<img class="' . $cls . '" src="' . $src . '" alt="' . htmlspecialchars($name, ENT_QUOTES) . '" loading="lazy">';
}
$branch = $_SESSION['branch'] ?? 'laguna';
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Testimonials — SIPPERÉ Café</title>
<link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@500;600&family=Cormorant+Garamond:ital,wght@0,500;0,600;1,500;1,600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{--bg:#0c0b09;--card:#14120e;--line:#2b261b;--gold:#c9a84c;--cream:#f2ecdd;--muted:#9d957f;--serif:'Cinzel',serif;--disp:'Cormorant Garamond',serif}
body{font-family:'Jost',sans-serif;background:var(--bg);color:var(--cream);line-height:1.65;overflow-x:hidden}
a{color:inherit;text-decoration:none;transition:color .2s}
.wrap{max-width:1180px;margin:0 auto;padding:0 28px}
.eyebrow{font:500 11px var(--serif);letter-spacing:.34em;text-transform:uppercase;color:var(--gold)}
h1{font:600 clamp(36px,5vw,62px)/1.12 var(--serif);margin:18px 0 22px}
h2{font:600 clamp(25px,3.2vw,38px)/1.25 var(--serif);margin:8px 0}
h1 em,h2 em{font-family:var(--disp);color:var(--gold);font-size:1.15em}
.lead{color:var(--muted);font-weight:300;max-width:460px}
.hero{display:grid;grid-template-columns:1fr 1fr;gap:64px;align-items:center;padding-top:80px;padding-bottom:72px}
.btn{display:inline-block;margin-top:30px;padding:15px 34px;border:1px solid var(--gold);border-radius:2px;background:var(--gold);color:var(--bg);font:600 12px 'Jost',sans-serif;letter-spacing:.18em;text-transform:uppercase;cursor:pointer;transition:background .2s,color .2s}
.btn:hover{background:transparent;color:var(--gold)}
.card{display:flex;flex-direction:column;gap:20px;padding:32px;background:var(--card);border:1px solid var(--line);border-radius:4px;transition:border-color .3s,transform .3s,box-shadow .3s}
.card:hover{border-color:var(--gold);transform:translateY(-5px);box-shadow:0 24px 48px -20px #000}
.spot{padding:44px;border-color:var(--gold);box-shadow:14px 14px 0 -1px var(--bg),14px 14px 0 0 var(--line)}
.spot .quote{font-size:23px}
.stars{color:var(--gold);letter-spacing:4px;font-size:13px}
.quote{flex:1;font:italic 500 19px/1.65 var(--disp)}
.who{display:flex;align-items:center;gap:14px;padding-top:20px;border-top:1px solid var(--line);font-size:12px;color:var(--muted);line-height:1.5}
.who strong{display:block;font-size:14.5px;font-weight:500;color:var(--cream)}
.who small{margin-left:auto;text-align:right;letter-spacing:.08em}
.av{flex:none;width:54px;height:54px;border-radius:50%;object-fit:cover;background:#e8dcc0;border:1px solid var(--gold);padding:2px}
.spot .av{width:72px;height:72px}
.stats{display:grid;grid-template-columns:repeat(4,1fr);border-top:1px solid var(--line);border-bottom:1px solid var(--line)}
.stats div{padding:32px 12px;text-align:center;font-size:10.5px;letter-spacing:.2em;text-transform:uppercase;color:var(--muted)}
.stats div+div{border-left:1px solid var(--line)}
.stats b{display:block;font:600 36px var(--serif);color:var(--gold);margin-bottom:4px}
.head{text-align:center;margin:96px 0 44px}
.head .lead{margin:0 auto}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(330px,100%),1fr));gap:24px}
.tabs{display:flex;flex-wrap:wrap;justify-content:center;gap:4px 28px;margin-bottom:36px;border-bottom:1px solid var(--line)}
.tab{padding:12px 2px;border:0;border-bottom:2px solid transparent;background:none;color:var(--muted);cursor:pointer;font:500 12px 'Jost',sans-serif;letter-spacing:.14em;text-transform:uppercase}
.tab.on{border-color:var(--gold);color:var(--gold)}
.empty{grid-column:1/-1;text-align:center;padding:56px 20px;border:1px solid var(--line);color:var(--muted)}
.cta{margin:96px auto;padding:64px 24px;text-align:center;background:var(--card);border:1px solid var(--gold);outline:1px solid var(--line);outline-offset:8px}
.cta .lead{margin:0 auto}

/* Header at footer mula sa menu.php (solid colors) */
.top-strip{display:flex;justify-content:center;align-items:center;background:#050403;color:var(--gold);padding:9px 16px 7px;font:500 10.5px var(--serif);letter-spacing:.36em;text-transform:uppercase;border-bottom:1px solid #8a6f2e;white-space:nowrap}
.top-strip i{width:4px;height:4px;background:var(--gold);transform:rotate(45deg);margin:0 14px}
header{position:sticky;top:0;z-index:50;background:#0a0907;border-bottom:1px solid var(--line)}
.header-inner{max-width:1240px;margin:0 auto;padding:0 32px;height:76px;display:flex;align-items:center;gap:16px}
.brand{display:flex;align-items:center;gap:13px;margin-right:auto;white-space:nowrap;font:600 20px var(--serif);letter-spacing:.1em}
.brand em{font:italic 600 23px var(--disp);color:var(--gold);letter-spacing:0}
.brand-icon{display:grid;place-items:center;width:40px;height:40px;border-radius:50%;background:var(--gold);color:var(--bg);box-shadow:inset 0 0 0 3px var(--bg),inset 0 0 0 4px var(--gold)}
#mainNav{display:flex;align-items:center;gap:4px}
#mainNav a,#mainNav summary{padding:8px 14px;font-size:12px;font-weight:500;letter-spacing:.14em;text-transform:uppercase;color:var(--muted);cursor:pointer;list-style:none;border-bottom:1px solid transparent}
#mainNav a:hover,#mainNav summary:hover{color:var(--cream)}
#mainNav a.active{color:var(--gold);border-color:var(--gold)}
.mobile-only{display:none}
.acct{position:relative}
.acct-menu{position:absolute;right:0;top:calc(100% + 14px);min-width:210px;display:flex;flex-direction:column;padding:8px;background:#14110a;border:1px solid #5d4a1d;border-radius:14px}
.cart-btn{display:flex;align-items:center;gap:10px;height:44px;padding:0 7px 0 18px;border:1px solid #8a6f2e;border-radius:99px;background:none;color:var(--gold);font:600 12px 'Jost';letter-spacing:.14em;cursor:pointer}
.cart-btn b{display:grid;place-items:center;min-width:30px;height:30px;border-radius:99px;background:var(--gold);color:var(--bg)}
.nav-toggle{display:none;width:42px;height:42px;border-radius:50%;border:1px solid var(--line);background:none;color:var(--gold);font-size:18px}
.drawer{position:fixed;inset:0 0 0 auto;z-index:90;width:min(400px,100%);display:flex;flex-direction:column;justify-content:center;gap:12px;padding:32px;text-align:center;background:#100e0a;border-left:1px solid #8a6f2e;visibility:hidden;transform:translateX(100%);transition:.35s}
.drawer.show{visibility:visible;transform:none}
.drawer .btn{margin-top:8px}
.dentil{height:9px;background:url("data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' width='14' height='9'><path fill='%238a6f2e' d='M0 0h7v9H0z'/></svg>")}
.meander{height:16px;margin:6px 0;background:url("data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' width='16' height='16'><path d='M0 13H16M13 13V3H3V10H10V6' fill='none' stroke='%23c9a84c' stroke-width='1.4'/></svg>") repeat-x}
footer{background:#050403;border-top:1px solid #8a6f2e;color:var(--muted)}
.footer-main{padding:28px 32px}
.footer-inner,.footer-bottom{max-width:1240px;margin:0 auto;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:20px}
.footer-links{display:flex;flex-wrap:wrap;gap:26px;font-size:11.5px;letter-spacing:.16em;text-transform:uppercase}
.footer-bottom{margin-top:26px;padding-top:20px;border-top:1px solid var(--line);font-size:11.5px}
.footer-bottom a{color:var(--gold)}
/* Elegant details */
.head h2::after{content:'◆';display:block;font-size:9px;color:var(--gold);margin:10px 0 6px}
.card{position:relative}
.card::after{content:'';position:absolute;inset:7px;border:1px solid var(--line);pointer-events:none}
.spot::after{border-color:#5d4a1d}
/* Modal */
#modal{position:fixed;inset:0;z-index:100;display:grid;place-items:center;padding:16px;background:rgba(3,3,2,.9);opacity:0;visibility:hidden;transition:.3s}
#modal.show{opacity:1;visibility:visible}
.box{position:relative;display:grid;grid-template-columns:300px 1fr;width:100%;max-width:860px;max-height:92vh;overflow-y:auto;background:#12100b;border:1px solid #8a6f2e;transform:translateY(24px);transition:.35s}
.show .box{transform:none}
.side{margin:12px;padding:40px 26px;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;gap:16px;background:#0a0907;border:1px solid #5d4a1d}
.side p{font-size:13px;color:var(--muted)}
.form{padding:40px 40px 34px}
.x{position:absolute;top:16px;right:16px;width:36px;height:36px;border-radius:50%;border:1px solid var(--line);background:#12100b;color:var(--cream);cursor:pointer}
.lbl{display:block;margin-top:22px;font-size:10.5px;letter-spacing:.2em;text-transform:uppercase;color:var(--gold)}
.form input[type=text],.form textarea{width:100%;padding:10px 0;background:none;border:0;border-bottom:1px solid #4a3d1c;color:var(--cream);font:300 15px 'Jost';outline:0;resize:none}
.form input[type=text]:focus,.form textarea:focus{border-color:var(--gold)}
.seg{display:grid;grid-template-columns:1fr 1fr;margin-top:10px;border:1px solid #4a3d1c}
.seg input{position:absolute;opacity:0}
.seg span{display:block;padding:11px;text-align:center;font-size:12px;letter-spacing:.16em;text-transform:uppercase;color:var(--muted);cursor:pointer}
.seg input:checked+span{background:var(--gold);color:var(--bg);font-weight:600}
.seg input:focus-visible+span{outline:2px solid var(--cream)}
.pick{background:none;border:0;padding:0 3px;font-size:34px;color:#3a321f;cursor:pointer}
.pick.on{color:var(--gold)}
#mood{margin-left:12px;font:italic 500 19px var(--disp);color:var(--muted)}
.count{text-align:right;font-size:11px;color:var(--muted)}
#rError{color:#e06b5d;font-size:13px;min-height:20px}
.form .btn{width:100%;margin-top:6px}
@media(max-width:900px){
 .nav-toggle{display:block}.header-inner{padding:0 14px;height:66px;gap:8px}
 #mainNav{display:none;position:absolute;top:100%;left:0;right:0;flex-direction:column;align-items:stretch;padding:10px 18px 18px;background:#0a0907;border-bottom:1px solid var(--line)}
 header.open #mainNav{display:flex}.mobile-only{display:block}.acct-menu{position:static}
 header .brand{font-size:15px;gap:8px}header .brand em{font-size:17px}.brand-icon{width:34px;height:34px}
 .cart-btn{height:38px;padding:0 4px 0 10px;gap:6px}.cart-btn b{min-width:28px;height:28px}
 .top-strip .ts-x{display:none}
 .hero{grid-template-columns:1fr;gap:44px;padding-top:48px}.spot{padding:28px;box-shadow:none}
 .stats{grid-template-columns:1fr 1fr}.stats div:nth-child(3){border-left:0}
}
@media(max-width:720px){.box{grid-template-columns:1fr}.side{display:none}.form{padding:56px 22px 26px}}
@media(max-width:380px){header .brand em{display:none}.cart-btn span{display:none}}
</style>
</head>
<body>
<div class="top-strip">Laguna<i></i>Manila<i class="ts-x"></i><span class="ts-x">Anno MMXXVI</span></div>
<header id="top">
 <div class="header-inner">
  <a href="index.php" class="brand"><span class="brand-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8h1a4 4 0 0 1 0 8h-1M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4zM6 1v3M10 1v3M14 1v3"/></svg></span>SIPPERÉ <em>Café</em></a>
  <nav id="mainNav">
   <a href="index.php">Home</a><a href="order-type.php">Menu</a><a href="testimonial.php" class="active">Testimonials</a><a href="includes/about-us.php">About Us</a><a href="includes/hotel-industry.php" class="mobile-only">Hotel Business</a>
   <?php if ($isLoggedIn): ?>
   <details class="acct"><summary>Account ▾</summary><div class="acct-menu"><a href="profile.php">Profile</a><a href="dashboard.php">Dashboard</a><a href="orders.php">My Orders</a><a href="my-reservations.php">My Reservations</a><a href="attendance.php">Attendance</a><a href="log-out.php">Logout</a></div></details>
   <?php else: ?><a href="log-in.php">Login</a><?php endif; ?>
  </nav>
  <button type="button" class="cart-btn" id="cartOpen"><span>CART</span><b id="cartCount">0</b></button>
  <button type="button" class="nav-toggle" id="menuBtn" aria-label="Toggle menu">☰</button>
 </div>
</header>
<aside class="drawer" id="drawer" aria-label="Your cart">
 <div class="eyebrow"><?= ucfirst($branch) ?> branch</div><h2>Your <em>Cart</em></h2>
 <p id="cpText" style="color:var(--muted)"></p>
 <a href="cart.php" class="btn">View Cart &amp; Checkout</a>
 <button type="button" class="btn" id="cartClose">Keep Browsing</button>
 <a href="order-type.php">Change Order Type</a>
</aside>

<?php
function card($name, $sub, $msg, $side, $r = 5, $cls = '', $data = '') { ?>
 <article class="card <?= $cls ?>" <?= $data ?>>
  <div class="stars"><?= str_repeat('★', $r) . str_repeat('☆', 5 - $r) ?></div>
  <div class="quote">“<?= e($msg) ?>”</div>
  <div class="who"><?= avatar($name) ?><span><strong><?= e($name) ?></strong><?= e($sub) ?></span><small><?= $side ?></small></div>
 </article>
<?php }
[$n, $role, $br, , $date, $msg] = $partners[0];
?>
<main class="wrap">
 <section class="hero">
  <div>
   <div class="eyebrow">Since 2026</div>
   <h1>What Our <em>Partners</em> Say</h1>
   <p class="lead">Voices from our business partners and guests across both branches.</p>
   <button type="button" class="btn" data-review>Write a Review</button>
  </div>
  <?php card($n, $role, $msg, ucfirst($br) . '<br>' . $date, 5, 'spot'); ?>
 </section>

 <div class="stats">
  <div><b><?= $totalReviews ?>+</b>Total Reviews</div><div><b>5.0</b>Avg. Rating</div><div><b>2</b>Branches</div><div><b>12+</b>Partners</div>
 </div>

 <div class="head"><div class="eyebrow">Business Partners</div><h2>Trusted by <em>Professionals</em></h2><p class="lead">Featured testimonials from partner businesses and corporate clients.</p></div>
 <div class="grid">
 <?php foreach (array_slice($partners, 1) as [$n, $role, $br, , $date, $msg]) card($n, $role, $msg, ucfirst($br) . '<br>' . $date); ?>
 </div>

 <div class="head"><div class="eyebrow">Community Reviews</div><h2>From Our <em>Guests</em></h2><p class="lead">Reviews shared by visitors who love SIPPERÉ Café.</p></div>
 <div class="tabs">
 <?php foreach (['all'=>'All Reviews','laguna'=>'Laguna','manila'=>'Manila','5'=>'★ 5 Stars','4'=>'★ 4 Stars'] as $k => $label): ?>
  <button type="button" class="tab <?= $k === 'all' ? 'on' : '' ?>" data-filter="<?= $k ?>"><?= $label ?></button>
 <?php endforeach; ?>
 </div>
 <div class="grid">
 <?php if (!$testimonials): ?><div class="empty">No community reviews yet. Be the first to share your experience!</div><?php endif; ?>
 <?php foreach ($testimonials as $t) {
    $r = max(0, min(5, (int)$t['rating']));
    card($t['name'], ucfirst($t['branch']) . ' Branch', $t['message'], date('M j, Y', strtotime($t['created_at'])), $r, 'review', 'data-branch="' . e($t['branch']) . '" data-rating="' . $r . '"');
 } ?>
 </div>

 <div class="cta"><div class="eyebrow">Your Turn</div><h2>Share Your <em>Story</em></h2><p class="lead">Your honest review helps us improve and helps new guests know what to expect.</p><button type="button" class="btn" data-review>Write a Review</button></div>
</main>

<footer>
 <div class="dentil"></div><div class="meander"></div>
 <div class="footer-main">
  <div class="footer-inner">
   <div class="brand" style="margin:0"><span class="brand-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8h1a4 4 0 0 1 0 8h-1M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4zM6 1v3M10 1v3M14 1v3"/></svg></span>SIPPERÉ Café</div>
   <div class="footer-links"><a href="index.php">Home</a><a href="menu.php">Menu</a><a href="testimonial.php">Testimonials</a><a href="includes/about-us.php">About Us</a><a href="includes/hotel-industry.php">Hotel Business</a></div>
  </div>
  <div class="footer-bottom"><span>© <?= date('Y') ?> SIPPERÉ Café. All rights reserved.</span><span>Developed by <a href="https://www.instagram.com/_theprnx.gvara/" target="_blank" rel="noopener noreferrer">Prince Edward Guevara</a></span></div>
 </div>
</footer>

<div id="modal">
 <div class="box" role="dialog" aria-modal="true" aria-labelledby="mTitle">
  <button type="button" class="x" id="close" aria-label="Close">✕</button>
  <div class="side"><span class="brand-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8h1a4 4 0 0 1 0 8h-1M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4zM6 1v3M10 1v3M14 1v3"/></svg></span><div class="eyebrow">Guest Book</div><h2>Every cup has a <em>story</em></h2><p>Tell us about yours. Your words help other guests and help us serve you better.</p></div>
  <div class="form">
   <h2 id="mTitle">Write a <em>Review</em></h2>
   <label class="lbl" for="rName">Your name</label><input type="text" id="rName" maxlength="100" placeholder="Maria Santos">
   <span class="lbl">Branch visited</span>
   <div class="seg"><label><input type="radio" name="branch" value="laguna" checked><span>Laguna</span></label><label><input type="radio" name="branch" value="manila"><span>Manila</span></label></div>
   <span class="lbl">Your rating</span>
   <div><?php for ($i = 1; $i <= 5; $i++): ?><button type="button" class="pick on" data-val="<?= $i ?>" aria-label="<?= $i ?> stars">★</button><?php endfor; ?><span id="mood">Excellent</span></div>
   <label class="lbl" for="rMessage">Your experience</label><textarea id="rMessage" rows="3" maxlength="500" placeholder="The coffee, the food, the ambiance…"></textarea>
   <div class="count"><span id="chars">0</span> / 500</div>
   <div id="rError" role="alert"></div>
   <button type="button" class="btn" id="send">Submit Review</button>
  </div>
 </div>
</div>

<script>
const $=id=>document.getElementById(id), all=s=>document.querySelectorAll(s);
$('menuBtn').onclick=()=>$('top').classList.toggle('open');
const drawer=o=>$('drawer').classList.toggle('show',o);
$('cartOpen').onclick=()=>{const n=+$('cartCount').textContent;$('cpText').textContent=n?n+' item(s) waiting for checkout.':'Your cart is empty.';drawer(true)};
$('cartClose').onclick=()=>drawer(false);
fetch('cart_handler.php?count=1').then(r=>r.json()).then(d=>$('cartCount').textContent=d.count||0).catch(()=>{});

all('.tab').forEach(b=>b.onclick=()=>{
  all('.tab').forEach(x=>x.classList.toggle('on',x===b));
  const f=b.dataset.filter;
  all('.review').forEach(c=>c.style.display=(f==='all'||c.dataset.branch===f||c.dataset.rating===f)?'':'none');
});

let rating=5;
const modal=$('modal'), show=o=>{modal.classList.toggle('show',o);if(o)setTimeout(()=>$('rName').focus(),320);document.body.style.overflow=o?'hidden':''};
all('[data-review]').forEach(b=>b.onclick=()=>show(true));
$('close').onclick=()=>show(false);
modal.onclick=ev=>{if(ev.target===modal)show(false)};
document.addEventListener('keydown',ev=>{if(ev.key==='Escape'){show(false);drawer(false)}});
all('.pick').forEach(s=>s.onclick=()=>{rating=+s.dataset.val;all('.pick').forEach(x=>x.classList.toggle('on',+x.dataset.val<=rating));$('mood').textContent=['Poor','Fair','Good','Great','Excellent'][rating-1]});

$('rMessage').oninput=ev=>$('chars').textContent=ev.target.value.length;
$('send').onclick=async()=>{
  const name=$('rName').value.trim(), message=$('rMessage').value.trim(), err=$('rError'), btn=$('send');
  err.textContent='';
  if(!name) return err.textContent='Please enter your name.';
  if(message.length<10) return err.textContent='Review must be at least 10 characters.';
  const fd=new FormData();
  fd.append('name',name);fd.append('branch',document.querySelector('input[name=branch]:checked').value);fd.append('rating',rating);fd.append('message',message);
  btn.disabled=true;btn.textContent='Submitting...';
  try{
    const data=await (await fetch('testimonials_handler.php',{method:'POST',body:fd})).json();
    if(data.success){btn.textContent='Thank you!';setTimeout(()=>location.reload(),1500);return}
    err.textContent=data.message||'Something went wrong.';
  }catch(ex){err.textContent='Network error. Please try again.'}
  btn.disabled=false;btn.textContent='Submit Review';
};
</script>
</body>
</html>