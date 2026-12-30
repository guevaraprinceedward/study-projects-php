<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include 'config.php';

// ── SESSION CHECK (guest allowed) ─────────────────────────────────────────
$isLoggedIn = false;
if (isset($_SESSION["user"])) {
    $uid   = (int)($_SESSION["user"]["id"] ?? 0);
    $uname = $conn->real_escape_string($_SESSION["user"]["username"] ?? '');
    $chk   = $conn->query("SELECT id FROM users WHERE id = $uid AND username = '$uname' LIMIT 1");
    if ($chk && $chk->num_rows > 0) {
        $isLoggedIn = true;
    } else {
        session_unset(); session_destroy();
    }
}

// ── BRANCH (shared with menu.php / reservation-menu.php) ──────────────────
$branch = $_SESSION['branch'] ?? 'laguna';
if (isset($_GET['branch']) && in_array($_GET['branch'], ['laguna', 'manila'])) {
    $branch = $_GET['branch'];
    $_SESSION['branch'] = $branch;
}
$branchEsc = $conn->real_escape_string($branch);

// Number of Packages Combo available in the chosen branch (nice teaser on the cards)
$pkgCount = 0;
$pk = $conn->query("SELECT COUNT(*) AS c FROM products WHERE category = 'packages' AND branch = '$branchEsc'");
if ($pk) $pkgCount = (int)($pk->fetch_assoc()['c'] ?? 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Choose Order Type — SIPPERÉ Café</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400;500;600;700&family=Cormorant+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400;1,500;1,600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<noscript><style>.intro{display:none!important}.rv{opacity:1!important;transform:none!important}body.intro-lock{overflow:auto!important}</style></noscript>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
    /* ── DARK IMPERIAL THEME: black marble · premium gold (no crimson) ── */
    --bg:#0a0907;--surface:#12100b;--card:#17140d;--border:#2e2616;
    --gold:#c9a84c;--gold-bright:#e6c777;--gold-dim:#8a6f2e;--gold-deep:#5d4a1d;
    --cream:#f0ead8;--text:#e6dfcc;--muted:#8d8368;
    --green-lt:#6aaa52;--sidebar-w:270px;
    --serif:'Cinzel','Cormorant Garamond',serif;--disp:'Cormorant Garamond',serif;
    --ease:cubic-bezier(.2,.8,.2,1);--ease-gate:cubic-bezier(.77,0,.18,1);
}
html{scroll-behavior:smooth}
body{font-family:'Jost',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;overflow-x:hidden;-webkit-font-smoothing:antialiased;text-rendering:optimizeLegibility}
body.intro-lock{overflow:hidden}
/* warm ambient light (kapareho ng index.php) */
body::before{content:'';position:fixed;inset:0;pointer-events:none;z-index:0;
    background:radial-gradient(ellipse 70% 50% at 8% 0%,rgba(201,168,76,.08),transparent 55%),radial-gradient(ellipse 55% 70% at 92% 100%,rgba(90,21,34,.14),transparent 55%)}
a{color:inherit}
:focus-visible{outline:2px solid var(--gold);outline-offset:3px}

/* ── ARCHITECTURAL ORNAMENT PRIMITIVES ── */
.meander{height:16px;background:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='16' height='16'><path d='M0 13H16M13 13V3H3V10H10V6' fill='none' stroke='%23c9a84c' stroke-width='1.4'/></svg>") repeat-x center;opacity:.8}
.dentil{height:9px;background:repeating-linear-gradient(90deg,var(--gold-dim) 0 7px,transparent 7px 14px);border-top:1px solid var(--gold-dim)}
.pilaster{position:relative;width:34px;flex:none;
    background:repeating-linear-gradient(90deg,rgba(0,0,0,.6) 0 2px,transparent 2px 6px),linear-gradient(90deg,#17120a 0%,#6f5a26 34%,#d9b95a 50%,#7a622a 66%,#17120a 100%);
    border-left:1px solid rgba(0,0,0,.6);border-right:1px solid rgba(0,0,0,.6);}
.pilaster::before,.pilaster::after{content:'';position:absolute;left:-6px;right:-6px;height:13px;border-radius:2px;background:linear-gradient(180deg,#f0d78e,#8a6f2e);box-shadow:0 4px 10px rgba(0,0,0,.5)}
.pilaster::before{top:0}
.pilaster::after{bottom:0}
.steps i{display:block;height:9px;background:linear-gradient(180deg,#8a6f2e,#2e2410);border-top:1px solid #e6c777;box-shadow:0 5px 12px rgba(0,0,0,.5)}
.steps i:nth-child(2){margin:0 -12px}
.steps i:nth-child(3){margin:0 -24px}
.frieze{position:relative;z-index:1}
.frieze .meander{margin:6px 0}

/* ── INTRO: temple gates part to reveal the page ── */
.intro{position:fixed;inset:0;z-index:9999;pointer-events:all;visibility:visible}
.intro.gone{visibility:hidden;pointer-events:none}
.gate{position:absolute;top:0;bottom:0;width:50.2%;background:
      repeating-linear-gradient(90deg,rgba(255,255,255,.012) 0 2px,transparent 2px 9px),
      linear-gradient(180deg,#0d0b07,#060504);
    transition:transform 1.15s var(--ease-gate);will-change:transform;z-index:1}
.gate.gl{left:0;border-right:1px solid var(--gold-dim)}
.gate.gr{right:0;border-left:1px solid var(--gold-dim)}
.gate::after{content:'';position:absolute;top:0;bottom:0;width:18px;background:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='16' height='16'><path d='M0 13H16M13 13V3H3V10H10V6' fill='none' stroke='%23c9a84c' stroke-width='1.2'/></svg>") repeat-y center;opacity:.6}
.gate.gl::after{right:6px}.gate.gr::after{left:6px}
.intro.open .gate.gl{transform:translateX(-101%)}
.intro.open .gate.gr{transform:translateX(101%)}
.intro-emblem{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);z-index:3;text-align:center;opacity:0;transition:opacity .5s ease}
.intro.show .intro-emblem{opacity:1}
.intro.open .intro-emblem{opacity:0;transition:opacity .35s ease}
.intro-wreath{width:116px;height:116px;display:block;margin:0 auto 18px;transform:scale(.8) rotate(-12deg);transition:transform 1.3s var(--ease)}
.intro.show .intro-wreath{transform:scale(1) rotate(0)}
.intro-wreath g.leaf{opacity:0}
.intro-word{font-family:var(--serif);font-size:13px;font-weight:500;letter-spacing:.42em;text-transform:uppercase;color:var(--gold);padding-left:.42em}
.intro-line{position:relative;width:170px;height:1px;background:var(--border);margin:18px auto 0;overflow:hidden}
.intro-line span{position:absolute;inset:0;background:linear-gradient(90deg,var(--gold-dim),var(--gold-bright));transform:scaleX(0);transform-origin:left}
.intro.show .intro-line span{animation:introBar 1.25s var(--ease) .1s forwards}
@keyframes introBar{to{transform:scaleX(1)}}

/* leaf-by-leaf wreath bloom */
@keyframes leafIn{from{opacity:0;transform:scale(.3)}to{opacity:1;transform:scale(1)}}
.intro.show .intro-wreath g.leaf{animation:leafIn .5s var(--ease) forwards;transform-box:fill-box;transform-origin:center}

/* ── PAGE EXIT VEIL ── */
.veil{position:fixed;inset:0;z-index:9998;background:#060504;opacity:0;pointer-events:none;transition:opacity .38s ease}
body.leaving .veil{opacity:1;pointer-events:all}

/* ── STAGGERED REVEAL (starts when gates open) ── */
.rv{opacity:0;transform:translateY(26px);transition:opacity .9s var(--ease),transform .9s var(--ease);transition-delay:calc(var(--d,0) * 1s)}
body.ready .rv{opacity:1;transform:none}
.rv-mask{overflow:hidden;padding-bottom:.14em;margin-bottom:-.14em}
.rv-mask span{display:inline-block;transform:translateY(112%);transition:transform 1.05s var(--ease);transition-delay:calc(var(--d,0) * 1s)}
body.ready .rv-mask span{transform:none}

/* ── TOP STRIP ── */
.top-strip{position:relative;z-index:101;background:#050403;color:var(--gold);text-align:center;padding:9px 16px 7px;font-family:var(--serif);font-size:10.5px;font-weight:500;letter-spacing:.36em;text-transform:uppercase;border-bottom:1px solid var(--gold-dim)}
.top-strip i{display:inline-block;width:4px;height:4px;background:var(--gold);transform:rotate(45deg);margin:0 14px;vertical-align:middle;opacity:.7}
@media(max-width:640px){.top-strip{letter-spacing:.2em;font-size:9.5px}.top-strip .ts-x{display:none}}

/* ── HEADER (kapareho ng index.php) ── */
header{position:sticky;top:0;z-index:100;background:rgba(10,9,7,.95);border-bottom:1px solid transparent;transition:border-color .3s}
header.scrolled,header.nav-open{border-bottom-color:var(--border)}
.header-inner{max-width:1240px;margin:0 auto;padding:0 32px;height:76px;display:flex;align-items:center;gap:16px}
.brand{display:flex;align-items:center;gap:13px;text-decoration:none;min-width:0;margin-right:auto}
.brand-icon{flex:none;width:40px;height:40px;border-radius:50%;display:flex;align-items:center;justify-content:center;background:linear-gradient(155deg,var(--gold-bright),var(--gold-dim));box-shadow:0 4px 16px -4px rgba(201,168,76,.6),inset 0 0 0 3px var(--bg),inset 0 0 0 4px rgba(201,168,76,.55);transition:transform .4s var(--ease)}
.brand:hover .brand-icon{transform:rotate(-14deg)}
.brand-name{display:flex;align-items:baseline;gap:.28em;white-space:nowrap;line-height:1;font-family:var(--serif);font-size:20px;font-weight:600;color:var(--cream);letter-spacing:.1em}
.brand-name .bn-cafe{color:var(--gold);font-family:var(--disp);font-style:italic;font-weight:600;letter-spacing:.02em;font-size:23px}
#mainNav{display:flex;align-items:center;gap:4px}
#mainNav a,.acct-btn{position:relative;font:500 12px 'Jost',sans-serif;letter-spacing:.14em;text-transform:uppercase;color:var(--muted);text-decoration:none;padding:8px 14px;background:none;border:0;cursor:pointer;transition:color .2s}
#mainNav>a::after{content:'';position:absolute;left:14px;right:14px;bottom:2px;height:1px;background:var(--gold);transform:scaleX(0);transform-origin:left;transition:transform .35s var(--ease)}
#mainNav a:hover,.acct-btn:hover{color:var(--cream)}
#mainNav>a:hover::after,#mainNav>a.active::after{transform:scaleX(1)}
#mainNav a.active{color:var(--gold)}
.acct{position:relative}
.acct-btn::after{content:'';display:inline-block;width:5px;height:5px;margin-left:8px;border:solid currentColor;border-width:0 1px 1px 0;transform:translateY(-2px) rotate(45deg)}
.acct-menu{position:absolute;right:0;top:calc(100% + 14px);min-width:210px;padding:8px;background:#14110a;border:1px solid var(--gold-deep);border-radius:14px;box-shadow:0 24px 40px -18px #000;display:flex;flex-direction:column;opacity:0;visibility:hidden;transform:translateY(-6px);transition:opacity .2s,transform .2s,visibility 0s .2s}
.acct.open .acct-menu{opacity:1;visibility:visible;transform:none;transition:opacity .2s,transform .2s}
#mainNav .acct-menu a{padding:11px 12px;border-radius:8px}
#mainNav .acct-menu a:hover{background:rgba(201,168,76,.1)}

/* cart button */
.cart-btn{display:flex;align-items:center;gap:10px;height:44px;margin-left:8px;padding:0 7px 0 18px;border:1px solid var(--gold-dim);border-radius:100px;background:rgba(201,168,76,.08);color:var(--gold-bright);font:600 12px 'Jost',sans-serif;letter-spacing:.14em;text-transform:uppercase;cursor:pointer;transition:background .25s,border-color .25s,transform .25s var(--ease)}
.cart-btn:hover{background:rgba(201,168,76,.18);border-color:var(--gold-bright);transform:translateY(-2px)}
.cart-btn svg{width:18px;height:18px;flex:none}
.cart-count{display:grid;place-items:center;min-width:30px;height:30px;padding:0 7px;border-radius:15px;background:linear-gradient(180deg,#f0d78e,#b8903a);color:#1a1400;font-size:12px;letter-spacing:0;transition:transform .25s var(--ease)}
.cart-btn.bump .cart-count{transform:scale(1.25)}
.nav-toggle{display:none;position:relative;flex:none;width:44px;height:44px;border:1px solid var(--border);border-radius:50%;background:rgba(201,168,76,.06);cursor:pointer}
.nav-toggle span{position:absolute;left:12px;right:12px;height:1.5px;background:var(--gold);transition:transform .3s var(--ease),opacity .2s}
.nav-toggle span:nth-child(1){top:15px}.nav-toggle span:nth-child(2){top:21px}.nav-toggle span:nth-child(3){top:27px}
header.nav-open .nav-toggle span:nth-child(1){transform:translateY(6px) rotate(45deg)}
header.nav-open .nav-toggle span:nth-child(2){opacity:0}
header.nav-open .nav-toggle span:nth-child(3){transform:translateY(-6px) rotate(-45deg)}

/* ── CART PANEL ── */
.cart-shade{position:fixed;inset:0;z-index:199;background:rgba(0,0,0,.65);opacity:0;visibility:hidden;transition:opacity .3s,visibility 0s .3s}
.cart-panel{position:fixed;top:0;right:0;bottom:0;z-index:200;width:min(400px,100%);display:flex;flex-direction:column;background:linear-gradient(180deg,#17130c,#0c0a07);border-left:1px solid var(--gold-dim);transform:translateX(102%);visibility:hidden;transition:transform .4s var(--ease),visibility 0s .4s}
body.cart-open{overflow:hidden}
body.cart-open .cart-shade{opacity:1;visibility:visible;transition:opacity .3s}
body.cart-open .cart-panel{transform:none;visibility:visible;transition:transform .4s var(--ease)}
.cp-head{display:flex;align-items:center;justify-content:space-between;padding:24px 26px 18px}
.cp-head h2{font:600 19px var(--serif);letter-spacing:.1em;text-transform:uppercase;color:var(--cream)}
.cp-head small{display:block;margin-top:5px;font-size:11px;letter-spacing:.18em;text-transform:uppercase;color:var(--gold)}
.cp-close{width:38px;height:38px;border-radius:50%;border:1px solid var(--border);background:none;color:var(--cream);font-size:15px;cursor:pointer}
.cp-close:hover{border-color:var(--gold)}
.cp-body{flex:1;overflow-y:auto;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:30px 32px}
.cp-seal{position:relative;width:132px;height:132px;display:grid;place-items:center;margin-bottom:24px;border-radius:50%;border:1px solid var(--gold-dim);box-shadow:inset 0 0 0 7px #100d08,inset 0 0 0 8px rgba(201,168,76,.35);color:var(--gold-bright)}
.cp-seal svg{width:44px;height:44px}
.cp-num{position:absolute;right:2px;top:4px;display:grid;place-items:center;min-width:38px;height:38px;padding:0 8px;border-radius:19px;background:linear-gradient(180deg,#f0d78e,#b8903a);color:#1a1400;font-weight:700}
.cp-num[hidden]{display:none}
.cp-title{font:italic 600 30px/1.2 var(--disp);color:var(--gold-bright);margin-bottom:10px}
.cp-text{font-size:14px;font-weight:300;line-height:1.8;color:var(--muted);max-width:30ch}
.cp-foot{padding:20px 26px 26px;border-top:1px solid var(--border);display:flex;flex-direction:column;gap:10px}
.cp-btn{display:flex;align-items:center;justify-content:center;height:50px;border-radius:100px;border:1px solid var(--gold-dim);color:var(--gold-bright);text-decoration:none;font-size:12.5px;font-weight:600;letter-spacing:.12em;text-transform:uppercase;transition:background .25s,border-color .25s}
.cp-btn:hover{border-color:var(--gold-bright);background:rgba(201,168,76,.1)}
.cp-btn.solid{background:linear-gradient(180deg,#e6c777,#b8903a);border-color:#f0d78e;color:#1a1400}
.cp-btn.solid:hover{background:var(--cream)}
.cp-btn[hidden]{display:none}
.cp-note{text-align:center;font-size:12px;color:var(--muted);margin-top:4px}
.cp-note a{color:var(--gold)}

/* ── PAGE HERO ── */
.page-hero{position:relative;z-index:1;text-align:center;padding:70px 32px 26px;max-width:780px;margin:0 auto}
.page-eyebrow{display:inline-flex;align-items:center;gap:12px;font-family:var(--serif);font-size:11px;font-weight:500;letter-spacing:.32em;text-transform:uppercase;color:var(--gold);margin-bottom:22px}
.page-eyebrow::before,.page-eyebrow::after{content:'';width:34px;height:1px;background:var(--gold-dim)}
.page-hero h1{font-family:var(--serif);font-size:clamp(30px,4.4vw,50px);font-weight:600;color:var(--cream);line-height:1.22;letter-spacing:.015em;margin-bottom:6px}
.page-hero h1 em{font-family:var(--disp);font-style:italic;font-weight:600;font-size:1.12em;letter-spacing:0;background:linear-gradient(180deg,#f5dc92 0%,#c9a84c 55%,#9a7a2e 100%);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;color:transparent;padding-right:.08em}
.orn{display:flex;align-items:center;justify-content:center;gap:12px;margin:22px 0 20px}
.orn span{width:80px;height:1px;background:linear-gradient(90deg,transparent,var(--gold-dim))}
.orn span:last-child{transform:scaleX(-1)}
.orn svg{width:38px;height:38px;flex:none}
.page-hero p{font-size:15px;color:var(--muted);line-height:1.85;font-weight:300;max-width:560px;margin:0 auto}

/* ── BRANCH BAR (pill buttons unchanged in form) ── */
.branch-bar{position:relative;z-index:1;display:flex;justify-content:center;align-items:center;gap:10px;padding:14px 32px 54px;flex-wrap:wrap}
.branch-bar .lbl{font-family:var(--serif);font-size:11px;font-weight:500;letter-spacing:.24em;text-transform:uppercase;color:var(--gold-dim);margin-right:6px}
.branch-btn{display:flex;align-items:center;gap:8px;padding:9px 22px;border-radius:100px;border:1px solid var(--border);color:var(--muted);font-size:12px;font-weight:500;letter-spacing:.1em;text-transform:uppercase;text-decoration:none;transition:all .25s ease}
.branch-btn:hover{border-color:var(--gold-dim);color:var(--gold)}
.branch-btn.active{border-color:var(--gold);color:var(--gold);background:rgba(201,168,76,.1)}
.branch-dot{width:7px;height:7px;border-radius:50%;background:var(--gold-dim)}
.branch-btn.active .branch-dot{background:var(--gold-bright);box-shadow:0 0 8px rgba(230,199,119,.7)}

/* ── CHOICES: two temple fronts ── */
.choices{position:relative;z-index:1;max-width:1180px;margin:0 auto;padding:0 40px 120px;display:grid;grid-template-columns:1fr 1fr;column-gap:clamp(72px,9vw,128px);row-gap:80px}
.choice{position:relative;display:flex;flex-direction:column;text-decoration:none;color:inherit;transition:transform .45s var(--ease),filter .45s var(--ease)}
.choice:hover{transform:translateY(-8px)}
.choice::after{content:'';position:absolute;left:-30px;right:-30px;bottom:-34px;height:40px;background:radial-gradient(closest-side,rgba(201,168,76,.3),transparent);opacity:0;transition:opacity .4s;pointer-events:none}
.choice:hover::after{opacity:1}

/* pediment */
.cn-pediment{position:relative;height:104px;margin:0 -10px}
.cn-pediment svg.tri{position:absolute;inset:0;width:100%;height:100%;overflow:visible}
.cn-emblem{position:absolute;left:50%;bottom:6px;width:90px;height:90px;transform:translateX(-50%);display:flex;align-items:center;justify-content:center}
.cn-emblem svg.wr{position:absolute;inset:0;width:100%;height:100%}
.cn-emblem .ico{position:relative;width:28px;height:28px;color:var(--gold-bright);transition:transform .5s var(--ease)}
.choice:hover .cn-emblem .ico{transform:scale(1.18) rotate(-6deg)}
/* entablature */
.cn-entab{background:linear-gradient(180deg,#a8883a,#5d4a1d);border-top:1px solid #e6c777;margin:0 -10px}
.cn-entab .dentil{background:repeating-linear-gradient(90deg,#1a150b 0 7px,transparent 7px 14px);border-top:none}
.cn-entab .meander{height:22px;background-color:#0d0a05;opacity:1}
/* body between pilasters */
.cn-body{display:flex;align-items:stretch;padding:0 4px}
.cn-body > .pilaster{margin:0 6px}
.cn-inner{flex:1;display:flex;flex-direction:column;padding:34px 26px 30px;text-align:center;background:linear-gradient(180deg,#17130c,#0f0c07);border-bottom:1px solid #000;position:relative}
.cn-inner::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,var(--gold-dim),transparent)}
.cn-num{font-family:var(--serif);font-size:11px;font-weight:500;letter-spacing:.34em;color:var(--gold-dim);margin-bottom:12px;padding-left:.34em}
.choice h2{font-family:var(--serif);font-size:27px;font-weight:600;color:var(--cream);margin-bottom:12px;letter-spacing:.06em}
.choice p{font-size:14px;color:var(--muted);line-height:1.8;margin-bottom:22px;font-weight:300;flex:1}
.choice ul{list-style:none;margin-bottom:28px;display:flex;flex-direction:column;gap:10px;text-align:left;padding:18px 4px 0;border-top:1px solid var(--border)}
.choice li{font-size:12.5px;color:var(--text);display:flex;gap:10px;align-items:flex-start;line-height:1.55;font-weight:300}
.choice li svg{flex-shrink:0;margin-top:3px;color:var(--gold)}
.choice-cta{display:inline-flex;align-items:center;justify-content:center;gap:10px;padding:14px 24px;background:linear-gradient(180deg,#e6c777,#b8903a);border:1px solid #f0d78e;border-radius:2px;font-size:13px;font-weight:600;letter-spacing:.12em;text-transform:uppercase;color:#1a1400;position:relative;overflow:hidden;transition:filter .2s;box-shadow:0 16px 30px -14px rgba(201,168,76,.45)}
.choice-cta::after{content:'';position:absolute;top:0;left:-60%;width:35%;height:100%;background:linear-gradient(115deg,transparent,rgba(255,255,255,.4),transparent);transform:skewX(-18deg);transition:left .65s ease}
.choice:hover .choice-cta{filter:brightness(1.07)}
.choice:hover .choice-cta::after{left:130%}
.choice-cta svg{transition:transform .3s var(--ease)}
.choice:hover .choice-cta svg{transform:translateX(5px)}
.choice.alt .choice-cta{background:transparent;border:1px solid var(--gold-dim);color:var(--gold);box-shadow:none}
.choice.alt:hover .choice-cta{background:rgba(201,168,76,.1);border-color:var(--gold-bright);color:var(--gold-bright);filter:none}
.choice .steps{margin-top:0}

/* building-up animation for each temple (runs when gates open) */
.choice .cn-pediment{opacity:0;transform:translateY(-22px);transition:opacity .8s var(--ease),transform .9s var(--ease);transition-delay:calc(var(--d,0) * 1s + .35s)}
.choice .cn-entab{opacity:0;transform:scaleX(.82);transition:opacity .7s var(--ease),transform .8s var(--ease);transition-delay:calc(var(--d,0) * 1s + .22s)}
.choice .pilaster{transform:scaleY(0);transform-origin:bottom;transition:transform 1s var(--ease);transition-delay:calc(var(--d,0) * 1s + .1s)}
.choice .cn-inner{opacity:0;transition:opacity .9s var(--ease);transition-delay:calc(var(--d,0) * 1s + .5s)}
.choice .steps i{opacity:0;transform:scaleX(.6);transition:opacity .7s var(--ease),transform .8s var(--ease);transition-delay:calc(var(--d,0) * 1s)}
body.ready .choice .cn-pediment{opacity:1;transform:none}
body.ready .choice .cn-entab{opacity:1;transform:none}
body.ready .choice .pilaster{transform:none}
body.ready .choice .cn-inner{opacity:1}
body.ready .choice .steps i{opacity:1;transform:none}
/* choice wrapper itself must not be hidden by .rv — it animates its own parts */
.choice.no-rv{opacity:1;transform:none}

/* ── FOOTER (kapareho ng index.php) ── */
footer{position:relative;z-index:1;background:#050403;color:rgba(240,234,216,.65);border-top:1px solid var(--gold-dim)}
.footer-main{padding:30px 32px 28px}
.footer-inner{max-width:1240px;margin:0 auto;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:20px}
.footer-brand{display:flex;align-items:center;gap:12px;font-family:var(--serif);font-size:16px;font-weight:600;letter-spacing:.14em;color:var(--cream)}
.footer-brand .dot{width:30px;height:30px;border-radius:50%;background:linear-gradient(155deg,var(--gold-bright),var(--gold-dim));display:flex;align-items:center;justify-content:center}
.footer-links{display:flex;gap:26px;flex-wrap:wrap}
.footer-links a{font-size:11.5px;color:rgba(240,234,216,.6);letter-spacing:.16em;text-transform:uppercase;text-decoration:none;transition:color .2s}
.footer-links a:hover{color:var(--gold-bright)}
.footer-bottom{max-width:1240px;margin:26px auto 0;padding-top:20px;border-top:1px solid rgba(201,168,76,.2);display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px;font-size:11.5px;color:rgba(240,234,216,.45)}
footer a.credit{color:var(--gold);text-decoration:none}
footer a.credit:hover{color:var(--cream);text-decoration:underline}

.top-strip{display:flex;align-items:center;justify-content:center;white-space:nowrap;overflow:hidden}
html{overflow-x:clip}body{overflow-x:clip}
@media(max-width:900px){
    .header-inner{padding:0 16px;height:68px;gap:10px}
    .nav-toggle{display:block}
    #mainNav{position:absolute;top:100%;left:0;right:0;flex-direction:column;align-items:stretch;gap:0;padding:6px 18px 18px;background:#0a0907;border-bottom:1px solid var(--border);max-height:calc(100vh - 68px);max-height:calc(100dvh - 68px);overflow-y:auto;opacity:0;visibility:hidden;transform:translateY(-8px);transition:opacity .25s,transform .25s,visibility 0s .25s}
    header.nav-open #mainNav{opacity:1;visibility:visible;transform:none;transition:opacity .25s,transform .25s}
    #mainNav>a{padding:15px 6px;border-bottom:1px solid rgba(201,168,76,.12)}
    #mainNav>a::after{display:none}
    .acct-btn{display:none}
    .acct-menu{position:static;opacity:1;visibility:inherit;transform:none;background:none;border:0;box-shadow:none;padding:0;transition:none}
    .acct.open .acct-menu{visibility:inherit;transition:none}
    #mainNav .acct-menu a{padding:15px 6px;border-radius:0;border-bottom:1px solid rgba(201,168,76,.12)}
    .choices{grid-template-columns:minmax(0,1fr);max-width:560px;padding:0 30px 90px;row-gap:72px}
}
@media(max-width:560px){
    .header-inner{padding:0 12px;height:62px;gap:8px}
    #mainNav{max-height:calc(100dvh - 62px)}
    .brand{gap:9px}.brand-icon{width:34px;height:34px}
    .brand-name{font-size:15px;letter-spacing:.06em}.brand-name .bn-cafe{font-size:17px}
    .cart-btn{width:40px;height:40px;margin:0;padding:0;justify-content:center;position:relative}
    .cart-label{display:none}
    .cart-count{position:absolute;top:-6px;right:-6px;min-width:20px;height:20px;border-radius:10px;font-size:10.5px;padding:0 5px}
    .nav-toggle{width:40px;height:40px}
    .nav-toggle span:nth-child(1){top:13px}.nav-toggle span:nth-child(2){top:19px}.nav-toggle span:nth-child(3){top:25px}
    .page-hero{padding:46px 18px 18px}
    .choices{padding:0 20px 70px}
    .cn-inner{padding:30px 16px 26px}
    .pilaster{width:22px}
    .steps i:nth-child(2){margin:0 -6px}.steps i:nth-child(3){margin:0 -12px}
    .cn-pediment,.cn-entab{margin:0 -6px}
    .footer-main{padding:28px 18px}
}
@media(max-width:560px){.branch-bar{padding-left:16px;padding-right:16px}.branch-bar .lbl{flex-basis:100%;text-align:center;margin:0 0 4px}.choice-cta{letter-spacing:.07em;padding:14px 10px;gap:8px;font-size:12px}}
@media(max-width:360px){.brand-name .bn-cafe{display:none}}
@media (prefers-reduced-motion: reduce){
    *{transition-duration:.01ms !important;animation-duration:.01ms !important;transition-delay:0s !important}
    .intro{display:none !important}
    .rv,.rv-mask span,.choice .cn-pediment,.choice .cn-entab,.choice .pilaster,.choice .cn-inner,.choice .steps i{opacity:1 !important;transform:none !important}
}
</style>
</head>
<body class="intro-lock">

<!-- Shared SVG sprite: gold materials -->
<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
<defs>
    <linearGradient id="tGold" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f0d78e"/><stop offset=".5" stop-color="#c9a84c"/><stop offset="1" stop-color="#7a5f22"/></linearGradient>
    <linearGradient id="tGoldDim" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#b8943f"/><stop offset="1" stop-color="#4a3a17"/></linearGradient>
</defs>
</svg>

<!-- Intro: temple gates part -->
<div class="intro" id="intro" aria-hidden="true">
    <div class="gate gl"></div>
    <div class="gate gr"></div>
    <div class="intro-emblem">
        <svg class="intro-wreath" viewBox="-40 -40 80 80"><g data-wreath="30" data-pairs="9" data-leaf="1"></g><path d="M0,-7 l6,7 l-6,7 l-6,-7 Z" fill="url(#tGold)"/></svg>
        <div class="intro-word">SIPPERÉ Café</div>
        <div class="intro-line"><span></span></div>
    </div>
</div>
<div class="veil" id="veil"></div>

<div class="top-strip">Laguna<i></i>Manila<i class="ts-x"></i><span class="ts-x">Anno MMXXVI</span></div>

<header id="acnHeader">
    <div class="header-inner">
        <a href="index.php" class="brand">
            <div class="brand-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="#0b0b09" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg></div>
            <span class="brand-name"><span class="bn-main">SIPPERÉ</span><span class="bn-cafe">Café</span></span>
        </a>

        <nav id="mainNav">
            <a href="index.php">Home</a>
            <a href="order-type.php" class="active">Menu</a>
            <a href="testimonial.php">Testimonials</a>
            <a href="includes/about-us.php">About Us</a>
            <?php if ($isLoggedIn): ?>
            <div class="acct" id="acct">
                <button type="button" class="acct-btn" id="acctBtn" aria-expanded="false">Account</button>
                <div class="acct-menu">
                    <a href="profile.php">Profile</a>
                    <a href="orders.php">My Orders</a>
                    <a href="my-reservations.php">My Reservations</a>
                    <a href="log-out.php">Logout</a>
                </div>
            </div>
            <?php else: ?>
            <a href="log-in.php">Login</a>
            <?php endif; ?>
        </nav>

        <button type="button" class="cart-btn" id="cartOpen" aria-haspopup="dialog" aria-controls="cartPanel">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 7h12l1.2 13H4.8L6 7z"/><path d="M9 10V6a3 3 0 0 1 6 0v4"/></svg><span class="cart-label">Cart</span><span class="cart-count" id="cartCount">0</span>
        </button>
        <button type="button" class="nav-toggle" id="navToggle" aria-label="Toggle menu" aria-controls="mainNav" aria-expanded="false"><span></span><span></span><span></span></button>
    </div>
</header>

<div class="cart-shade" id="cartShade"></div>
<aside class="cart-panel" id="cartPanel" role="dialog" aria-modal="true" aria-labelledby="cpHeading">
    <div class="cp-head">
        <div><h2 id="cpHeading">Your Cart</h2><small><?= ucfirst($branch) ?> branch</small></div>
        <button type="button" class="cp-close" id="cartClose" aria-label="Close cart">✕</button>
    </div>
    <div class="cp-body" aria-live="polite">
        <div class="cp-seal"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 7h12l1.2 13H4.8L6 7z"/><path d="M9 10V6a3 3 0 0 1 6 0v4"/></svg><span class="cp-num" id="cpNum" hidden></span></div>
        <div class="cp-title" id="cpTitle">Checking your cart…</div>
        <p class="cp-text" id="cpText"></p>
    </div>
    <div class="cp-foot">
        <a href="cart.php" class="cp-btn solid" id="cpView" hidden>View Cart &amp; Checkout</a>
        <a href="menu.php" class="cp-btn">Order Now</a>
        <a href="reservation-menu.php" class="cp-btn">Make a Reservation</a>
        <?php if (!$isLoggedIn): ?><p class="cp-note">New here? <a href="register.php">Create an account</a></p><?php endif; ?>
    </div>
</aside>

<section class="page-hero">
    <div class="page-eyebrow rv" style="--d:.05">Choose Your Path</div>
    <h1 class="rv-mask" style="--d:.15"><span>How would you like to <em>order?</em></span></h1>
    <div class="orn rv" style="--d:.3"><span></span><svg viewBox="-17 -17 34 34"><g data-wreath="12" data-pairs="6"></g></svg><span></span></div>
    <p class="rv" style="--d:.4">Get your coffee, meals and packages served fresh right now, or reserve them ahead for a date and time that works for you.</p>
</section>

<div class="branch-bar rv" style="--d:.5">
    <span class="lbl">Ordering from</span>
    <a href="?branch=laguna" class="branch-btn <?= $branch === 'laguna' ? 'active' : '' ?>"><span class="branch-dot"></span>Laguna</a>
    <a href="?branch=manila" class="branch-btn <?= $branch === 'manila' ? 'active' : '' ?>"><span class="branch-dot"></span>Manila</a>
</div>

<main class="choices">
    <a href="menu.php" class="choice no-rv" style="--d:.55">
        <div class="cn-pediment">
            <svg class="tri" viewBox="0 0 1000 104" preserveAspectRatio="none"><polygon points="0,104 500,6 1000,104" fill="#120f08" stroke="#c9a84c" stroke-width="1.5" vector-effect="non-scaling-stroke"/><polygon points="60,100 500,22 940,100" fill="none" stroke="#8a6f2e" stroke-width="1" stroke-dasharray="3 4" vector-effect="non-scaling-stroke"/></svg>
            <div class="cn-emblem">
                <svg class="wr" viewBox="-40 -40 80 80"><g data-wreath="32" data-pairs="9"></g></svg>
                <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg>
            </div>
        </div>
        <div class="cn-entab"><div class="dentil"></div><div class="meander"></div></div>
        <div class="cn-body">
            <div class="pilaster"></div>
            <div class="cn-inner">
                <div class="cn-num">I</div>
                <h2>Serve Now</h2>
                <p>Order right now and we prepare it fresh the moment you check out.</p>
                <ul>
                    <li><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>Made to order, no waiting for a set time</li>
                    <li><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>Checkout right after you pick your items</li>
                </ul>
                <span class="choice-cta">Order Now <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg></span>
            </div>
            <div class="pilaster"></div>
        </div>
        <div class="steps"><i></i><i></i><i></i></div>
    </a>

    <a href="reservation-menu.php" class="choice alt no-rv" style="--d:.8">
        <div class="cn-pediment">
            <svg class="tri" viewBox="0 0 1000 104" preserveAspectRatio="none"><polygon points="0,104 500,6 1000,104" fill="#120f08" stroke="#c9a84c" stroke-width="1.5" vector-effect="non-scaling-stroke"/><polygon points="60,100 500,22 940,100" fill="none" stroke="#8a6f2e" stroke-width="1" stroke-dasharray="3 4" vector-effect="non-scaling-stroke"/></svg>
            <div class="cn-emblem">
                <svg class="wr" viewBox="-40 -40 80 80"><g data-wreath="32" data-pairs="9"></g></svg>
                <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
            </div>
        </div>
        <div class="cn-entab"><div class="dentil"></div><div class="meander"></div></div>
        <div class="cn-body">
            <div class="pilaster"></div>
            <div class="cn-inner">
                <div class="cn-num">II</div>
                <h2>Reservation</h2>
                <p>Reserve your items for a date and time you choose, then pay now or pay later.</p>
                <ul>
                    <li><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>Your items are held for you until you arrive</li>
                    <li><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg><?= $pkgCount > 0 ? 'Includes ' . $pkgCount . ' Packages Combo at ' . ucfirst($branch) : 'Pick the date and time that suits you' ?></li>
                </ul>
                <span class="choice-cta">Make a Reservation <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg></span>
            </div>
            <div class="pilaster"></div>
        </div>
        <div class="steps"><i></i><i></i><i></i></div>
    </a>
</main>

<footer>
    <div class="frieze"><div class="dentil"></div><div class="meander"></div></div>
    <div class="footer-main">
        <div class="footer-inner">
            <div class="footer-brand"><div class="dot"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="#0b0b09" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/></svg></div>SIPPERÉ Café</div>
            <div class="footer-links">
                <a href="index.php">Home</a>
                <a href="menu.php">Menu</a>
                <a href="testimonial.php">Testimonials</a>
                <a href="includes/about-us.php">About Us</a>
            </div>
        </div>
        <div class="footer-bottom">
            <span>&copy; 2026 SIPPERÉ Café. All rights reserved.</span>
            <span>Developed by <a class="credit" href="https://www.instagram.com/_theprnx.gvara/" target="_blank" rel="noopener noreferrer">Prince Edward Guevara</a></span>
        </div>
    </div>
</footer>

<script>
/* Laurel wreath generator — two mirrored branches of leaf pairs into every [data-wreath] group */
(function(){
    var NS='http://www.w3.org/2000/svg';
    function el(n,a){var e=document.createElementNS(NS,n);for(var k in a)e.setAttribute(k,a[k]);return e}
    function wreath(g,R,pairs,leafMode){
        var rx=R*.23, ry=R*.095, n=0;
        [-1,1].forEach(function(s){
            var d='';
            for(var i=0;i<=24;i++){
                var th=(16+(152-16)*i/24)*Math.PI/180;
                d+=(i?'L':'M')+(s*R*Math.sin(th)).toFixed(2)+' '+(R*Math.cos(th)).toFixed(2);
            }
            g.appendChild(el('path',{d:d,fill:'none',stroke:'#8a6f2e','stroke-width':Math.max(.5,R*.045),'stroke-linecap':'round'}));
            for(var i=0;i<pairs;i++){
                var th=(22+(150-22)*i/(pairs-1))*Math.PI/180;
                var px=s*R*Math.sin(th), py=R*Math.cos(th);
                var tan=Math.atan2(-Math.sin(th), s*Math.cos(th))*180/Math.PI;
                [1,-1].forEach(function(o){
                    var cx=px+s*Math.sin(th)*o*R*.1, cy=py+Math.cos(th)*o*R*.1;
                    /* The rotation lives on a wrapper <g>, so the bloom animation (a CSS transform on the
                       leaf itself) can never override a leaf's angle in any browser. */
                    var holder=el('g',{transform:'translate('+cx.toFixed(2)+' '+cy.toFixed(2)+') rotate('+(tan+o*s*34).toFixed(1)+')'});
                    var leaf=el('ellipse',{cx:0,cy:0,rx:rx.toFixed(2),ry:ry.toFixed(2),fill:'url(#tGold)'});
                    if(leafMode){ leaf.setAttribute('class','leaf'); leaf.style.animationDelay=(.15+ (n++)*0.035).toFixed(3)+'s'; }
                    holder.appendChild(leaf);
                    g.appendChild(holder);
                });
            }
            g.appendChild(el('circle',{cx:(s*R*Math.sin(.2)).toFixed(2),cy:(R*Math.cos(.2)+R*.1).toFixed(2),r:(R*.07).toFixed(2),fill:'#e6c777'}));
        });
    }
    document.querySelectorAll('[data-wreath]').forEach(function(g){
        wreath(g, parseFloat(g.getAttribute('data-wreath')), parseInt(g.getAttribute('data-pairs'),10)||7, g.hasAttribute('data-leaf'));
    });
})();

/* Intro timeline: emblem blooms → gates part → page builds in */
(function(){
    var body = document.body, intro = document.getElementById('intro');
    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var seen = false;
    try { seen = sessionStorage.getItem('acnIntroSeen') === '1'; } catch(e){}
    function reveal(){ body.classList.remove('intro-lock'); body.classList.add('ready'); }
    function finish(){ if (intro){ intro.classList.add('gone'); setTimeout(function(){ if (intro.parentNode) intro.parentNode.removeChild(intro); }, 50); } }

    if (reduced || !intro){ reveal(); finish(); return; }

    if (seen){
        /* returning within this session: quick, gentle gate opening */
        intro.classList.add('open');
        setTimeout(reveal, 150);
        setTimeout(finish, 1250);
        return;
    }
    try { sessionStorage.setItem('acnIntroSeen','1'); } catch(e){}

    function start(){
        intro.classList.add('show');
        setTimeout(function(){ intro.classList.add('open'); }, 1700);   // gates part
        setTimeout(reveal, 2150);                                        // content builds while gates open
        setTimeout(finish, 3500);                                        // remove overlay
    }
    if (document.readyState === 'complete') start();
    else { window.addEventListener('load', start); setTimeout(function(){ if(!intro.classList.contains('show')) start(); }, 2500); }
})();

/* Smooth page exit: fade to black before navigating to another page */
(function(){
    var body = document.body;
    window.addEventListener('pageshow', function(e){ if (e.persisted) body.classList.remove('leaving'); });
    document.addEventListener('click', function(e){
        var a = e.target.closest ? e.target.closest('a[href]') : null;
        if (!a) return;
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        if (a.target && a.target !== '_self') return;
        var href = a.getAttribute('href');
        if (!href || href.charAt(0) === '#' || /^(mailto|tel|javascript):/i.test(href)) return;
        var url; try { url = new URL(a.href, location.href); } catch(err){ return; }
        if (url.origin !== location.origin) return;
        if (url.pathname === location.pathname && url.search === location.search) return;
        e.preventDefault();
        body.classList.add('leaving');
        setTimeout(function(){ location.href = url.href; }, 380);
    });
})();

/* Header: scroll border, mobile menu, account menu */
(function(){
    var header=document.getElementById('acnHeader'), tg=document.getElementById('navToggle'), acct=document.getElementById('acct'), ab=document.getElementById('acctBtn');
    function setNav(o){ header.classList.toggle('nav-open',o); tg.setAttribute('aria-expanded',String(o)); }
    function setAcct(o){ if(!acct) return; acct.classList.toggle('open',o); ab.setAttribute('aria-expanded',String(o)); }
    tg.addEventListener('click',function(){ setNav(!header.classList.contains('nav-open')); });
    if(ab) ab.addEventListener('click',function(){ setAcct(!acct.classList.contains('open')); });
    document.addEventListener('click',function(e){
        if(!header.contains(e.target)) setNav(false);
        if(acct && !acct.contains(e.target)) setAcct(false);
    });
    document.addEventListener('keydown',function(e){ if(e.key==='Escape'){ setNav(false); setAcct(false); } });
    window.addEventListener('resize',function(){ if(window.innerWidth>900) setNav(false); },{passive:true});
    window.addEventListener('scroll',function(){ header.classList.toggle('scrolled',window.scrollY>30); },{passive:true});
})();

/* Cart button + panel */
(function(){
    var body=document.body, open=document.getElementById('cartOpen'), close=document.getElementById('cartClose'), panel=document.getElementById('cartPanel');
    var badge=document.getElementById('cartCount'), num=document.getElementById('cpNum'), title=document.getElementById('cpTitle'), text=document.getElementById('cpText'), view=document.getElementById('cpView');

    function show(c){
        if(badge.textContent!==String(c)){ open.classList.add('bump'); setTimeout(function(){ open.classList.remove('bump'); },300); }
        badge.textContent=c;
        open.setAttribute('aria-label','Cart, '+c+(c===1?' item':' items'));
        num.textContent=c; num.hidden=c<1; view.hidden=c<1;
        title.textContent=c<1?'Your cart is empty':c+(c===1?' item':' items')+' waiting';
        text.textContent=c<1?'Start an order now, or reserve ahead for a date that works for you.':'Review your picks and check out when you are ready.';
    }
    function load(){
        fetch('cart_handler.php?count=1',{credentials:'same-origin'})
            .then(function(r){ if(!r.ok) throw new Error(); return r.json(); })
            .then(function(d){ show(Number(d.count)||0); })
            .catch(function(){
                num.hidden=true; view.hidden=false;
                title.textContent='Cart unavailable';
                text.textContent='We could not check your cart just now. You can still open it below.';
            });
    }
    function set(o){
        body.classList.toggle('cart-open',o);
        if(o){ load(); close.focus(); } else open.focus();
    }
    open.addEventListener('click',function(){ set(true); });
    close.addEventListener('click',function(){ set(false); });
    document.getElementById('cartShade').addEventListener('click',function(){ set(false); });
    document.addEventListener('keydown',function(e){
        if(!body.classList.contains('cart-open')) return;
        if(e.key==='Escape') set(false);
        if(e.key==='Tab'){   /* panatilihin ang focus sa loob ng panel */
            var f=Array.prototype.filter.call(panel.querySelectorAll('a,button'),function(x){ return !x.hidden; });
            var first=f[0], last=f[f.length-1];
            if(e.shiftKey && document.activeElement===first){ e.preventDefault(); last.focus(); }
            else if(!e.shiftKey && document.activeElement===last){ e.preventDefault(); first.focus(); }
        }
    });
    window.addEventListener('pageshow',function(e){ if(e.persisted){ body.classList.remove('cart-open'); load(); } });
    load();
})();
</script>

</body>
</html>