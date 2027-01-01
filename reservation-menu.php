<?php
    /**
     * reservation-menu.php (v4 — premium redesign) — reservation menu.
     * "Reserve" opens the customization modal first (size, hot/iced, sugar, add-ons, note, qty,
     * dine-in / take-out / pick-up). Only after "Reserve" in the modal is the item put in the cart.
     */
    if (session_status() === PHP_SESSION_NONE) 
        
        session_start();

    include 'config.php';
    include_once 'customize-lib.php';
    include_once 'reservation-init.php';

    // ── SESSION CHECK (optional - guest allowed) ──────────────────────────────
    $isLoggedIn = resValidUserId($conn) > 0;

    // ── BRANCH ────────────────────────────────────────────────────────────────
    $branch = $_SESSION['branch'] ?? 'laguna';
    
    if (isset($_GET['branch']) && in_array($_GET['branch'], ['laguna', 'manila'])) {
        
        $branch = $_GET['branch'];
        $_SESSION['branch'] = $branch;
    
    }

    // ── PRODUCTS + which ones can be customized (have sizes) ──────────────────
    $st = $conn->prepare("SELECT p.*, (SELECT COUNT(*) FROM product_sizes s WHERE s.product_id = p.id) AS size_count
                        FROM products p WHERE p.branch = ? ORDER BY p.id ASC");
                        
    $st->bind_param('s', $branch);
    $st->execute();
    $products = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $categories = $branch === 'manila'
        ? ['all' => 'All Items', 'packages' => 'Packages Combo', 'coffee' => 'Coffee', 'meals' => 'Meals', 'champagnes' => 'Champagnes']
        : ['all' => 'All Items', 'packages' => 'Packages Combo', 'mains' => 'Mains', 'sides' => 'Sides', 'drinks' => 'Drinks', 'desserts' => 'Desserts'];

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reserve — SIPPERÉ Café</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400;500;600;700&family=Cormorant+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400;1,500;1,600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>

    *,*::before,*::after {
        
        box-sizing:border-box;
        margin:0;
        padding:0
    
    }

    :root {
        
        --bg:#0b0b09;
        --surface:#131310;
        --card:#1a1a16;
        --border:#2c2c24;
        --gold:#c9a84c;
        --gold-dim:#8a6f2e;
        --green:#4a7a3a;
        --green-lt:#6aaa52;
        --cream:#f0ead8;
        --muted:#6b6b58;
        --text:#e8e4d8;
        --sidebar-w:270px;
        --red:#c0392b;
        --amber:#d4820a
    
    }

    html {
        
        scroll-behavior:smooth
    
    }

    body {
        
        font-family:'Jost',sans-serif;
        background:var(--bg);
        color:var(--text);
        min-height:100vh;
        position:relative;
        overflow-x:hidden;
        -webkit-font-smoothing:antialiased;
        text-rendering:optimizeLegibility
    
    }

    body::before {
        
        content:'';
        position:fixed;
        inset:0;
        background:radial-gradient(ellipse 70% 50% at 10% 0%,rgba(201,168,76,.07) 0%,transparent 55%),radial-gradient(ellipse 50% 70% at 90% 100%,rgba(74,122,58,.07) 0%,transparent 55%),radial-gradient(ellipse 100% 60% at 50% 50%,transparent 60%,rgba(0,0,0,.35) 100%);
        pointer-events:none;
        z-index:0
    
    }

    :focus-visible {
        
        outline:2px solid var(--gold);
        outline-offset:3px
    
    }

    /* ══ SIDEBAR ══ */
    #sidebarOverlay {
        
        position:fixed;
        inset:0;
        background:rgba(0,0,0,0);
        z-index:199;
        pointer-events:none;
        transition:background .4s
    
    }

    #sidebarOverlay.active {
        
        background:rgba(0,0,0,.6);
        pointer-events:all
    
    }

    #sidebar {
        
        position:fixed;
        top:0;
        left:0;
        width:min(var(--sidebar-w),86vw);
        height:100vh;
        height:100dvh;
        background:linear-gradient(180deg,#131310,#0e0e0b);
        border-right:1px solid var(--border);
        z-index:200;
        display:flex;
        flex-direction:column;
        transform:translateX(-105%);
        transition:transform .42s cubic-bezier(.4,0,.2,1)
    
    }

    #sidebar.open {
        
        transform:translateX(0);
        box-shadow:6px 0 40px rgba(0,0,0,.7)
    
    }

    .sb-header {
        
        padding:28px 24px 22px;
        border-bottom:1px solid var(--border);
        display:flex;
        align-items:center;
        justify-content:space-between;
        position:relative
    
    }

    .sb-header::after {
        
        content:'';
        position:absolute;
        left:24px;
        right:24px;
        bottom:-1px;
        height:1px;
        background:linear-gradient(90deg,var(--gold-dim),transparent)
    
    }

    .sb-brand {
        
        display:flex;
        align-items:center;
        gap:11px
    
    }

    .sb-brand-icon {
        
        width:34px;
        height:34px;
        border:1px solid var(--gold-dim);
        border-radius:50%;
        display:flex;
        align-items:center;
        justify-content:center
    
    }

    .sb-brand-name {
        
        font-family:'Cormorant Garamond',serif;
        font-size:16px;
        font-weight:600;
        color:var(--cream);
        line-height:1.2
    
    }

    .sb-brand-name span {
        
        display:block;
        font-size:10px;
        font-weight:400;
        font-family:'Jost',sans-serif;
        color:var(--gold);
        letter-spacing:.18em;
        text-transform:uppercase;
        margin-top:2px
    
    }

    .sb-close {
        
        width:30px;
        height:30px;
        border:1px solid var(--border);
        border-radius:50%;
        background:transparent;
        color:var(--muted);
        cursor:pointer;
        display:flex;
        align-items:center;
        justify-content:center;
        transition:all .2s
    
    }

    .sb-close:hover {
        
        color:var(--cream);
        border-color:var(--gold-dim)
    
    }

    .sb-nav {
        
        flex:1;
        padding:20px 16px;
        display:flex;
        flex-direction:column;
        gap:3px;
        overflow-y:auto
    
    }

    .sb-nav-label {
        
        font-size:9.5px;
        letter-spacing:.2em;
        text-transform:uppercase;
        color:var(--gold-dim);
        padding:4px 10px 9px;
        margin-top:6px
    
    }

    .sb-link {
        
        display:flex;
        align-items:center;
        gap:13px;
        padding:10px 14px;
        border-radius:5px;
        text-decoration:none;
        color:var(--muted);
        font-size:13.5px;
        border:1px solid transparent;transition:all .2s
    
    }
    
    .sb-link:hover{color:var(--cream);background:rgba(255,255,255,.04);padding-left:18px}
    .sb-link.active{color:var(--gold);background:rgba(201,168,76,.08);border-color:rgba(201,168,76,.14)}
    .sb-badge{margin-left:auto;background:var(--gold);color:#1a1400;font-size:10px;font-weight:700;min-width:20px;height:20px;border-radius:10px;display:inline-flex;align-items:center;justify-content:center;padding:0 6px}
    .sb-divider{height:1px;background:var(--border);margin:8px 0}
    .sb-footer{padding:16px;border-top:1px solid var(--border);display:flex;flex-direction:column;gap:4px}
    .sb-logout,.sb-login,.sb-register{display:flex;align-items:center;gap:12px;padding:11px 14px;border-radius:6px;text-decoration:none;font-size:13.5px;border:1px solid transparent}
    .sb-logout{color:#c0574a}.sb-logout:hover{background:rgba(192,87,74,.08)}
    .sb-login{color:var(--green-lt)}.sb-login:hover{background:rgba(74,122,58,.12)}
    .sb-register{color:var(--gold)}.sb-register:hover{background:rgba(201,168,76,.1)}

/* ══ TOP STRIP + HEADER ══ */
.top-strip{position:relative;z-index:101;background:#0e0e0b;border-bottom:1px solid var(--border);text-align:center;padding:8px 16px;font-size:10.5px;letter-spacing:.24em;text-transform:uppercase;color:var(--gold-dim)}
.top-strip b{font-weight:500;color:var(--gold)}
.top-strip i{display:inline-block;width:3px;height:3px;background:var(--gold-dim);transform:rotate(45deg);margin:0 12px;vertical-align:middle}
header{position:sticky;top:0;z-index:100;background:rgba(11,11,9,.9);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);border-bottom:1px solid var(--border)}
header::after{content:'';position:absolute;left:0;right:0;bottom:-1px;height:1px;background:linear-gradient(90deg,transparent,rgba(201,168,76,.55),transparent)}
.header-inner{max-width:1240px;margin:0 auto;padding:0 32px;height:70px;display:flex;align-items:center;justify-content:space-between}
.header-left{display:flex;align-items:center;gap:18px}
#sidebarToggle{width:40px;height:40px;border:1px solid var(--border);border-radius:6px;background:transparent;color:var(--muted);cursor:pointer;display:flex;align-items:center;justify-content:center;transition:all .2s}
#sidebarToggle:hover{color:var(--gold);border-color:var(--gold-dim)}
.hb{display:flex;flex-direction:column;gap:5px;width:18px}
.hb span{display:block;height:1.5px;background:currentColor;border-radius:2px;transition:transform .3s,opacity .3s,width .3s;transform-origin:center}
.hb span:nth-child(3){width:12px}
#sidebarToggle.open .hb span:nth-child(1){transform:translateY(6.5px) rotate(45deg)}
#sidebarToggle.open .hb span:nth-child(2){opacity:0;transform:scaleX(0)}
#sidebarToggle.open .hb span:nth-child(3){transform:translateY(-6.5px) rotate(-45deg);width:18px}
.brand{display:flex;align-items:center;gap:12px;text-decoration:none}
.brand-icon{width:36px;height:36px;border:1px solid var(--gold-dim);border-radius:50%;display:flex;align-items:center;justify-content:center}
.brand-name{font-family:'Cormorant Garamond',serif;font-size:23px;font-weight:600;color:var(--cream);letter-spacing:.06em}
.header-right{display:flex;align-items:center;gap:10px}
.header-home-link,.header-cart-pill{display:flex;align-items:center;gap:8px;padding:7px 16px;border:1px solid var(--border);border-radius:100px;color:var(--muted);font-size:12.5px;font-weight:500;letter-spacing:.06em;text-decoration:none;transition:all .2s}
.header-home-link:hover,.header-cart-pill:hover{color:var(--gold);border-color:var(--gold-dim)}
.header-cart-count{background:var(--gold);color:#1a1400;font-size:10px;font-weight:700;min-width:18px;height:18px;border-radius:9px;display:inline-flex;align-items:center;justify-content:center;padding:0 4px}
@media(max-width:640px){.header-home-link{display:none}}

/* ══ BRANCH BAR ══ */
.branch-bar{position:relative;z-index:1;display:flex;justify-content:center;gap:10px;padding:30px 32px 0}
.branch-btn{display:flex;align-items:center;gap:8px;padding:10px 24px;border-radius:100px;border:1px solid var(--border);color:var(--muted);font-size:12px;font-weight:500;letter-spacing:.1em;text-transform:uppercase;text-decoration:none;transition:all .25s}
.branch-btn:hover{border-color:var(--gold-dim);color:var(--gold)}
.branch-btn.active{border-color:var(--gold);color:var(--gold);background:rgba(201,168,76,.1)}
.branch-dot{width:7px;height:7px;border-radius:50%;background:var(--green-lt)}.branch-btn.active .branch-dot{background:var(--gold)}

/* ══ HERO ══ */
.hero{position:relative;z-index:1;text-align:center;padding:64px 32px 36px;max-width:780px;margin:0 auto}
.hero-eyebrow{display:inline-flex;align-items:center;gap:14px;font-size:11px;letter-spacing:.32em;text-transform:uppercase;color:var(--gold);margin-bottom:24px;font-weight:500}
.hero-eyebrow::before,.hero-eyebrow::after{content:'';width:44px;height:1px;background:linear-gradient(90deg,transparent,var(--gold-dim))}
.hero-eyebrow::after{transform:scaleX(-1)}
.hero h1{font-family:'Cormorant Garamond',serif;font-size:clamp(44px,6vw,78px);font-weight:600;line-height:1.04;color:var(--cream);letter-spacing:-.01em;margin-bottom:6px}
.hero h1 em{font-style:italic;font-weight:500;color:var(--gold)}
.hero-orn{display:flex;align-items:center;justify-content:center;gap:14px;margin:22px auto 22px;max-width:260px}
.hero-orn span{flex:1;height:1px;background:linear-gradient(90deg,transparent,var(--gold-dim))}
.hero-orn span:last-child{transform:scaleX(-1)}
.hero-orn i{width:6px;height:6px;border:1px solid var(--gold);transform:rotate(45deg)}
.hero p{font-size:15px;color:#8a8a76;line-height:1.8;font-weight:300;max-width:540px;margin:0 auto}
.branch-badge{display:inline-flex;align-items:center;gap:8px;background:rgba(201,168,76,.07);border:1px solid var(--gold-dim);border-radius:100px;padding:6px 16px;font-size:10.5px;letter-spacing:.18em;text-transform:uppercase;color:var(--gold);margin-top:24px}
.branch-badge::before{content:'';width:5px;height:5px;border-radius:50%;background:var(--gold)}

/* ══ MODE NOTE ══ */
a.mode-link{color:var(--gold);text-decoration:none;white-space:nowrap;font-weight:500;letter-spacing:.04em;border-bottom:1px solid var(--gold-dim);padding-bottom:1px;transition:color .2s}
a.mode-link:hover{color:var(--cream)}
.mode-note{position:relative;z-index:1;max-width:780px;margin:0 auto 34px;padding:0 32px}
.mode-note-inner{position:relative;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;background:linear-gradient(180deg,rgba(201,168,76,.07),rgba(201,168,76,.03));border:1px solid var(--gold-dim);border-radius:5px;padding:14px 20px;font-size:12.5px;color:#8a8a76;line-height:1.7;font-weight:300}
.mode-note-inner::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,var(--gold),transparent)}
.mode-note-inner strong{color:var(--gold);font-weight:500;letter-spacing:.06em}

/* ══ FILTER ══ */
.filter-bar{position:relative;z-index:1;display:flex;justify-content:center;gap:8px;padding:0 32px 40px;flex-wrap:wrap}
.filter-btn{font-family:'Jost',sans-serif;font-size:12px;font-weight:500;letter-spacing:.1em;text-transform:uppercase;padding:8px 20px;border-radius:100px;border:1px solid var(--border);background:transparent;color:var(--muted);cursor:pointer;transition:all .25s}
.filter-btn:hover,.filter-btn.active{border-color:var(--gold);color:var(--gold);background:rgba(201,168,76,.07)}

/* ══ SECTION HEAD ══ */
.menu-section{position:relative;z-index:1;max-width:1240px;margin:0 auto;padding:0 32px 60px}
.section-head{display:flex;align-items:center;gap:20px;margin-bottom:30px}
.section-head h2{font-family:'Cormorant Garamond',serif;font-size:26px;font-weight:600;font-style:italic;color:var(--cream);white-space:nowrap}
.section-head .sh-line{flex:1;height:1px;background:linear-gradient(90deg,var(--border),transparent)}
.section-head .sh-count{font-size:10.5px;letter-spacing:.2em;text-transform:uppercase;color:var(--gold-dim);white-space:nowrap}

/* ══ GRID + CARDS ══ */
.menu-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(296px,100%),1fr));gap:28px;transition:opacity .25s}
.menu-grid.fading{opacity:0}
.menu-card{position:relative;background:linear-gradient(180deg,#1c1c17 0%,#16160f 100%);border:1px solid var(--border);border-radius:6px;overflow:hidden;display:flex;flex-direction:column;opacity:0;transform:translateY(18px);transition:opacity .4s,transform .4s cubic-bezier(.2,.8,.3,1),border-color .3s,box-shadow .3s}
.menu-card::before{content:'';position:absolute;inset:8px;border:1px solid rgba(201,168,76,0);border-radius:3px;pointer-events:none;z-index:3;transition:border-color .45s}
.menu-card.visible{opacity:1;transform:none}
.menu-card:hover{border-color:var(--gold-dim);box-shadow:0 26px 60px rgba(0,0,0,.6),0 0 0 1px rgba(201,168,76,.06)}
.menu-card:hover::before{border-color:rgba(201,168,76,.26)}
.menu-card.visible:hover{transform:translateY(-6px)}
.menu-card.out-of-stock{opacity:.55}
.card-img-wrap{position:relative;aspect-ratio:16/11;overflow:hidden;background:var(--surface)}
.card-img-wrap img{width:100%;height:100%;object-fit:cover;transition:transform .7s cubic-bezier(.2,.8,.3,1);display:block}
.menu-card:hover .card-img-wrap img{transform:scale(1.07)}
.card-img-wrap::after{content:'';position:absolute;inset:0;background:linear-gradient(180deg,rgba(0,0,0,0) 45%,rgba(22,22,15,.85) 100%);pointer-events:none}
.img-placeholder{width:100%;height:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;color:var(--muted);font-size:12px;letter-spacing:.16em;text-transform:uppercase}
.img-placeholder svg{opacity:.3}
.oos-badge{position:absolute;top:16px;left:16px;z-index:4;background:rgba(192,57,43,.92);color:#fff;font-size:10px;font-weight:600;letter-spacing:.12em;text-transform:uppercase;padding:5px 11px;border-radius:3px}
.cz-badge{position:absolute;top:16px;right:16px;z-index:4;background:rgba(11,11,9,.78);backdrop-filter:blur(6px);border:1px solid var(--gold-dim);color:var(--gold);font-size:9.5px;font-weight:500;letter-spacing:.14em;text-transform:uppercase;padding:5px 11px;border-radius:3px}
.card-body{padding:20px 24px 24px;display:flex;flex-direction:column;flex:1;gap:4px}
.card-category{display:flex;align-items:center;gap:10px;font-size:10px;letter-spacing:.22em;text-transform:uppercase;color:var(--gold);font-weight:500}
.card-category::before{content:'';width:18px;height:1px;background:var(--gold-dim)}
.card-name{font-family:'Cormorant Garamond',serif;font-size:23px;font-weight:600;color:var(--cream);line-height:1.18;margin:4px 0 2px;letter-spacing:.005em}
.card-desc{font-size:13px;color:#7d7d69;line-height:1.7;font-weight:300;flex:1;margin-bottom:14px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:44px}
.stock-wrap{margin-bottom:16px}
.stock-top{display:flex;align-items:center;justify-content:space-between;margin-bottom:6px}
.stock-label{font-size:9.5px;letter-spacing:.16em;text-transform:uppercase;color:var(--muted)}
.stock-text{font-size:10px;font-weight:500;letter-spacing:.04em}
.s-green{color:var(--green-lt)}.s-amber{color:var(--amber)}.s-red{color:var(--red)}
.stock-bar-bg{height:2px;background:var(--border);border-radius:2px;overflow:hidden}
.stock-bar-fill{height:100%;border-radius:2px;transition:width .4s}
.stock-bar-fill.s-green{background:var(--green-lt)}.stock-bar-fill.s-amber{background:var(--amber)}.stock-bar-fill.s-red{background:var(--red)}
.card-footer{display:flex;align-items:center;justify-content:space-between;padding-top:18px;border-top:1px solid var(--border);margin-top:auto}
.card-price{font-family:'Cormorant Garamond',serif;font-size:27px;font-weight:700;color:var(--gold);line-height:1;letter-spacing:.01em}
.card-price span{font-size:15px;font-weight:400;font-family:'Jost',sans-serif;color:var(--gold-dim);margin-right:3px}
.card-price small{display:block;font-family:'Jost',sans-serif;font-size:9.5px;font-weight:400;color:var(--muted);letter-spacing:.18em;text-transform:uppercase;margin-bottom:5px}
.add-btn{display:flex;align-items:center;gap:8px;padding:10px 18px;background:var(--green);border:none;border-radius:3px;font-family:'Jost',sans-serif;font-size:12.5px;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:#fff;cursor:pointer;transition:background .2s,transform .15s}
.add-btn:hover{background:var(--green-lt)}.add-btn:active{transform:scale(.95)}
.add-btn.added{background:var(--gold);color:#000}
.add-btn:disabled{background:var(--muted);cursor:not-allowed;opacity:.5}
.empty-state{text-align:center;padding:90px 20px;color:var(--muted)}
.empty-state h3{font-family:'Cormorant Garamond',serif;font-size:28px;font-style:italic;color:var(--text);margin-bottom:8px}

/* Package combo highlight */
.menu-card[data-category="packages"]{border-color:rgba(201,168,76,.4);background:linear-gradient(180deg,#201e15 0%,#17160f 100%)}
.menu-card[data-category="packages"] .card-img-wrap::before{content:'Package Combo';position:absolute;top:16px;right:16px;z-index:4;background:var(--gold);color:#1a1400;font-size:9.5px;font-weight:600;letter-spacing:.14em;text-transform:uppercase;padding:5px 11px;border-radius:3px}
.menu-card[data-category="packages"] .cz-badge{top:auto;bottom:14px;right:16px}

/* ══ PAGINATION ══ */
.pagination-wrap{position:relative;z-index:1;display:flex;flex-direction:column;align-items:center;gap:14px;padding:20px 32px 90px}
.pagination-info{font-size:10.5px;letter-spacing:.18em;text-transform:uppercase;color:var(--muted)}
.pagination{display:flex;align-items:center;gap:6px;flex-wrap:wrap;justify-content:center}
.page-btn{font-family:'Jost',sans-serif;font-size:13px;font-weight:500;min-width:38px;height:38px;padding:0 12px;border-radius:3px;border:1px solid var(--border);background:transparent;color:var(--muted);cursor:pointer;transition:all .2s}
.page-btn:hover:not(:disabled){border-color:var(--gold-dim);color:var(--gold)}
.page-btn.active{border-color:var(--gold);color:var(--gold);background:rgba(201,168,76,.12)}
.page-btn:disabled{opacity:.3;cursor:not-allowed}
.page-ellipsis{color:var(--muted);padding:0 4px;line-height:38px}

/* ══ TOAST ══ */
#toast{position:fixed;bottom:30px;right:30px;z-index:999;background:var(--card);border:1px solid var(--gold-dim);border-radius:4px;padding:14px 20px;display:flex;align-items:center;gap:12px;font-size:14px;color:var(--cream);box-shadow:0 8px 32px rgba(0,0,0,.5);transform:translateY(20px);opacity:0;transition:all .3s;pointer-events:none;max-width:min(380px,calc(100vw - 40px))}
#toast.show{transform:none;opacity:1}
#toast .t-icon{color:var(--green-lt);flex-shrink:0}
#toast.error .t-icon{color:var(--red)}

/* ══ FOOTER ══ */
footer{position:relative;z-index:1;border-top:1px solid var(--border);padding:44px 32px 36px;text-align:center;background:linear-gradient(180deg,transparent,rgba(0,0,0,.35))}
footer::before{content:'';position:absolute;top:-1px;left:50%;transform:translateX(-50%);width:200px;height:1px;background:linear-gradient(90deg,transparent,var(--gold),transparent)}
.f-brand{font-family:'Cormorant Garamond',serif;font-size:24px;font-weight:600;color:var(--cream);letter-spacing:.08em;margin-bottom:4px}
.f-brand span{color:var(--gold);font-style:italic}
.f-tag{font-size:10px;letter-spacing:.28em;text-transform:uppercase;color:var(--gold-dim);margin-bottom:22px}
footer p{font-size:12px;color:var(--muted);line-height:1.9}footer p span{color:var(--gold-dim)}
footer a{color:var(--gold);text-decoration:none}footer a:hover{color:var(--cream);text-decoration:underline}

@media(max-width:640px){.header-inner{padding:0 16px}.hero{padding:48px 20px 32px}.menu-section{padding:0 16px 40px}.menu-grid{grid-template-columns:1fr;gap:20px}.pagination-wrap{padding:20px 16px 60px}.branch-bar{padding:22px 16px 0}.filter-bar{padding:0 16px 32px}.mode-note{padding:0 16px}.section-head h2{font-size:22px}}

/* ══ RESPONSIVE HEADER / BRAND / CART / TOP STRIP (v5) ══ */
html,body{max-width:100%}html{overflow-x:clip}body{overflow-x:clip}
.header-inner{gap:12px}
.header-left{min-width:0;flex:1 1 auto}
.header-right{flex:0 0 auto}
.brand{min-width:0;flex:0 1 auto}
.brand-icon{flex:0 0 auto;width:38px;height:38px;border:none;background:linear-gradient(155deg,#e6c777,#8a6f2e);box-shadow:0 4px 14px -4px rgba(201,168,76,.6),inset 0 0 0 3px var(--bg),inset 0 0 0 4px rgba(201,168,76,.55);transition:transform .4s cubic-bezier(.2,.8,.2,1)}
.brand:hover .brand-icon{transform:rotate(-14deg)}
.brand-name{display:flex;align-items:baseline;gap:.3em;white-space:nowrap;line-height:1;font-size:23px;letter-spacing:.07em;min-width:0}
.brand-name .bn-cafe{color:var(--gold);font-style:italic;font-weight:500;letter-spacing:.02em;font-size:1.08em}
#sidebarToggle{flex:0 0 auto}
.sb-brand-icon{background:linear-gradient(155deg,#e6c777,#8a6f2e);border:none}
/* cart pill */
.header-cart-pill{position:relative;gap:9px;padding:0 8px 0 16px;height:42px;border-color:var(--gold-dim);background:rgba(201,168,76,.07);color:var(--gold);-webkit-tap-highlight-color:transparent}
.header-cart-pill .cart-label{font-size:12px;font-weight:500;letter-spacing:.14em;text-transform:uppercase}
.header-cart-pill:hover{background:rgba(201,168,76,.16);border-color:var(--gold);color:var(--cream)}
.header-cart-pill .header-cart-count{min-width:26px;height:26px;border-radius:13px;font-size:11.5px;padding:0 6px;transition:transform .25s}
.header-cart-pill.bump .header-cart-count{transform:scale(1.35)}
/* top strip */
.top-strip{display:flex;align-items:center;justify-content:center;white-space:nowrap;overflow:hidden;padding:8px 14px}
.top-strip>*{flex:0 0 auto}
.top-strip i{margin:0 12px}
@media(max-width:900px){
  .header-inner{padding:0 20px}
}
@media(max-width:640px){
  .header-inner{padding:0 14px;height:64px}
  .header-left{gap:12px}
  .brand{gap:10px}
  .brand-name{font-size:19px}
  .header-cart-pill{width:44px;height:44px;padding:0;justify-content:center;border-radius:50%}
  .header-cart-pill .cart-label{display:none}
  .header-cart-pill .header-cart-count{position:absolute;top:-5px;right:-5px;min-width:20px;height:20px;border-radius:10px;font-size:10.5px;padding:0 5px;border:2px solid var(--bg)}
  .top-strip .ts-extra{display:none}
  .top-strip{letter-spacing:.16em;font-size:9.5px}
  .top-strip i{margin:0 10px}
  .filter-bar{gap:6px}.filter-btn{padding:7px 14px;font-size:11px}
  #toast{left:16px;right:16px;bottom:18px;max-width:none}
  .hero h1{font-size:clamp(38px,12vw,52px)}
  .mode-note-inner{flex-direction:column;align-items:flex-start;text-align:left}
  .card-body{padding:18px 18px 20px}
}
@media(max-width:420px){
  .header-inner{padding:0 12px;height:60px;gap:8px}
  .header-left{gap:10px}
  #sidebarToggle{width:38px;height:38px}
  .brand-icon{width:32px;height:32px}.brand-icon svg{width:15px;height:15px}
  .brand-name{font-size:16.5px;letter-spacing:.05em}
  .header-cart-pill{width:40px;height:40px}
  .top-strip{letter-spacing:.12em;font-size:9px}
  .top-strip i{margin:0 8px}
}
@media(max-width:350px){
  .brand-name{font-size:14.5px}
  .brand-icon{width:28px;height:28px}
  .top-strip .ts-mid,.top-strip i:first-of-type{display:none}
}

/* Menu-page design parity */
:root{
  --gold-bright:#e6c777;
  --gold-deep:#5d4a1d;
  --serif:'Cinzel','Cormorant Garamond',serif;
  --disp:'Cormorant Garamond',serif;
  --ease:cubic-bezier(.2,.8,.2,1)
}
.top-strip,header,.cart-panel,footer,.mhead,.filter-bar,.pagination-wrap{
  --muted:#8d8368;
  --border:#2e2616
}
.meander{
  height:16px;
  background:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='16' height='16'><path d='M0 13H16M13 13V3H3V10H10V6' fill='none' stroke='%23c9a84c' stroke-width='1.4'/></svg>") repeat-x center;
  opacity:.8
}
.dentil{
  height:9px;
  background:repeating-linear-gradient(90deg,var(--gold-dim) 0 7px,transparent 7px 14px);
  border-top:1px solid var(--gold-dim)
}
.pilaster{
  position:relative;
  width:34px;
  flex:none;
  background:repeating-linear-gradient(90deg,rgba(0,0,0,.6) 0 2px,transparent 2px 6px),linear-gradient(90deg,#17120a 0%,#6f5a26 34%,#d9b95a 50%,#7a622a 66%,#17120a 100%);
  border-left:1px solid rgba(0,0,0,.6);
  border-right:1px solid rgba(0,0,0,.6)
}
.pilaster::before,.pilaster::after{
  content:'';
  position:absolute;
  left:-6px;
  right:-6px;
  height:13px;
  border-radius:2px;
  background:linear-gradient(180deg,#f0d78e,#8a6f2e);
  box-shadow:0 4px 10px rgba(0,0,0,.5)
}
.pilaster::before{top:0}
.pilaster::after{bottom:0}
.frieze{position:relative;z-index:1}
.frieze .meander{margin:6px 0}

.top-strip{
  display:flex;
  align-items:center;
  justify-content:center;
  position:relative;
  z-index:101;
  background:#050403;
  color:var(--gold);
  text-align:center;
  padding:9px 16px 7px;
  font-family:var(--serif);
  font-size:10.5px;
  font-weight:500;
  letter-spacing:.36em;
  text-transform:uppercase;
  border-bottom:1px solid var(--gold-dim);
  white-space:nowrap;
  overflow:hidden
}
.top-strip i{
  display:inline-block;
  width:4px;
  height:4px;
  background:var(--gold);
  transform:rotate(45deg);
  margin:0 14px;
  vertical-align:middle;
  opacity:.7
}
header{
  position:sticky;
  top:0;
  z-index:100;
  background:rgba(10,9,7,.95);
  border-bottom:1px solid transparent;
  transition:border-color .3s
}
header.scrolled,header.nav-open{border-bottom-color:var(--border)}
.header-inner{
  max-width:1240px;
  margin:0 auto;
  padding:0 32px;
  height:76px;
  display:flex;
  align-items:center;
  gap:16px
}
.header-left{display:flex;align-items:center;gap:16px;min-width:0;margin-right:auto}
.brand{
  display:flex;
  align-items:center;
  gap:13px;
  text-decoration:none;
  min-width:0
}
.brand-icon{
  flex:none;
  width:40px;
  height:40px;
  border:none;
  border-radius:50%;
  display:flex;
  align-items:center;
  justify-content:center;
  background:linear-gradient(155deg,var(--gold-bright),var(--gold-dim));
  box-shadow:0 4px 16px -4px rgba(201,168,76,.6),inset 0 0 0 3px var(--bg),inset 0 0 0 4px rgba(201,168,76,.55);
  transition:transform .4s var(--ease)
}
.brand:hover .brand-icon{transform:rotate(-14deg)}
.brand-name{
  display:flex;
  align-items:baseline;
  gap:.28em;
  white-space:nowrap;
  line-height:1;
  font-family:var(--serif);
  font-size:20px;
  font-weight:600;
  color:var(--cream);
  letter-spacing:.1em
}
.brand-name .bn-cafe{
  color:var(--gold);
  font-family:var(--disp);
  font-style:italic;
  font-weight:600;
  letter-spacing:.02em;
  font-size:23px
}
#sidebarToggle{
  display:flex;
  align-items:center;
  justify-content:center;
  width:44px;
  height:44px;
  border:1px solid var(--border);
  border-radius:50%;
  background:rgba(201,168,76,.06);
  color:var(--gold)
}
#sidebarToggle.open .hb span:nth-child(1){transform:translateY(6.5px) rotate(45deg)}
#sidebarToggle.open .hb span:nth-child(2){opacity:0}
#sidebarToggle.open .hb span:nth-child(3){transform:translateY(-6.5px) rotate(-45deg);width:18px}
.header-right{display:flex;align-items:center;gap:10px}
.header-home-link,.header-cart-pill{
  display:flex;
  align-items:center;
  gap:10px;
  height:44px;
  padding:0 18px;
  border:1px solid var(--gold-dim);
  border-radius:100px;
  background:rgba(201,168,76,.08);
  color:var(--gold-bright);
  font:600 12px 'Jost',sans-serif;
  letter-spacing:.14em;
  text-transform:uppercase;
  text-decoration:none;
  transition:background .25s,border-color .25s,transform .25s var(--ease)
}
.header-home-link:hover,.header-cart-pill:hover{
  background:rgba(201,168,76,.18);
  border-color:var(--gold-bright);
  transform:translateY(-2px)
}
.header-cart-count{
  display:grid;
  place-items:center;
  min-width:30px;
  height:30px;
  padding:0 7px;
  border-radius:15px;
  background:linear-gradient(180deg,#f0d78e,#b8903a);
  color:#1a1400;
  font-size:12px;
  letter-spacing:0
}
.header-cart-pill.bump .header-cart-count{transform:scale(1.25)}

.cart-shade{
  position:fixed;
  inset:0;
  z-index:199;
  background:rgba(0,0,0,.65);
  opacity:0;
  visibility:hidden;
  transition:opacity .3s,visibility 0s .3s
}
.cart-panel{
  position:fixed;
  top:0;
  right:0;
  bottom:0;
  z-index:200;
  width:min(400px,100%);
  display:flex;
  flex-direction:column;
  background:linear-gradient(180deg,#17130c,#0c0a07);
  border-left:1px solid var(--gold-dim);
  transform:translateX(102%);
  visibility:hidden;
  transition:transform .4s var(--ease),visibility 0s .4s
}
body.cart-open{overflow:hidden}
body.cart-open .cart-shade{opacity:1;visibility:visible}
body.cart-open .cart-panel{transform:none;visibility:visible}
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
button.cp-btn{background:none;cursor:pointer;font-family:'Jost',sans-serif}
.cp-note{text-align:center;font-size:12px;color:var(--muted);margin-top:4px}
.cp-note a{color:var(--gold)}

.mhead{position:relative;z-index:1;max-width:1176px;margin:0 auto;padding:40px 32px 0}
.mhead .crumbs{display:flex;justify-content:center;align-items:center;gap:12px;margin-bottom:26px;list-style:none;font-size:10.5px;letter-spacing:.18em;text-transform:uppercase;color:var(--muted)}
.crumbs a{text-decoration:none;color:var(--muted)}
.crumbs a:hover{color:var(--gold-bright)}
.crumbs li+li::before{content:'';display:inline-block;width:26px;height:1px;margin-right:12px;vertical-align:middle;background:var(--gold-dim)}
.crumbs [aria-current]{color:var(--gold-bright)}
.mframe{display:flex;align-items:stretch;padding:0 8px;border-top:1px solid var(--gold-dim)}
.mframe .pilaster{width:36px;margin:0 6px}
.mcore{flex:1;min-width:0;text-align:center;padding:42px 24px 38px;background:radial-gradient(ellipse 65% 90% at 50% 0%,rgba(201,168,76,.13),transparent 70%),linear-gradient(180deg,#17130c,#0f0c07)}
.hero-eyebrow{display:inline-flex;align-items:center;gap:14px;font:500 11px var(--serif);letter-spacing:.32em;text-transform:uppercase;color:var(--gold);margin-bottom:16px}
.hero-eyebrow::before,.hero-eyebrow::after{content:'';width:34px;height:1px;background:var(--gold-dim)}
.mcore h1{font:600 clamp(36px,5.4vw,62px)/1.12 var(--serif);color:var(--cream);letter-spacing:.03em}
.mcore h1 em{font:italic 600 1.18em var(--disp);color:var(--gold-bright);letter-spacing:0}
.mcore .orn{display:flex;align-items:center;justify-content:center;gap:12px;margin:14px 0}
.orn span{width:80px;height:1px;background:linear-gradient(90deg,transparent,var(--gold-dim))}
.orn span:last-child{transform:scaleX(-1)}
.orn svg{width:36px;height:36px}
.mcore p{font-size:14.5px;font-weight:300;line-height:1.8;color:#a89d80;max-width:520px;margin:0 auto}
.mcore .branch-bar{position:relative;z-index:1;display:inline-flex;gap:4px;margin-top:26px;padding:5px;border:1px solid var(--border);border-radius:100px;background:#0b0905}
.mcore .branch-btn{display:flex;align-items:center;gap:8px;padding:11px 26px;border-radius:100px;border:0;font-size:12px;font-weight:500;letter-spacing:.12em;text-transform:uppercase;text-decoration:none;color:var(--muted);transition:background .25s,color .25s}
.mcore .branch-btn:hover{color:var(--gold-bright)}
.mcore .branch-btn.active{background:linear-gradient(180deg,#e6c777,#b8903a);color:#1a1400;font-weight:600}
.mcore .branch-dot{width:6px;height:6px;background:currentColor;transform:rotate(45deg)}
.mbase i{display:block;height:9px;background:linear-gradient(180deg,#8a6f2e,#2e2410);border-top:1px solid #e6c777}
.mbase i:nth-child(1){margin:0}
.mbase i:nth-child(2){margin:0 -12px}
.mbase i:nth-child(3){margin:0 -24px}

.filter-bar{
  position:sticky;
  top:77px;
  z-index:90;
  display:flex;
  justify-content:center;
  padding:14px 16px;
  margin:26px 0 28px;
  background:rgba(11,11,9,.97)
}
.filter-track{display:flex;gap:4px;max-width:100%;overflow-x:auto;scrollbar-width:none;padding:5px;border:1px solid var(--border);border-radius:100px;background:#12100b}
.filter-track::-webkit-scrollbar{display:none}
.filter-btn{flex:none;font:500 12px 'Jost',sans-serif;letter-spacing:.12em;text-transform:uppercase;padding:10px 22px;border:1px solid transparent;border-radius:100px;background:none;color:var(--muted);cursor:pointer;transition:color .2s,background .2s,border-color .2s}
.filter-btn:hover{color:var(--cream)}
.filter-btn.active{border-color:var(--gold);color:var(--gold-bright);background:rgba(201,168,76,.12)}
.catalog{position:relative;z-index:1}

.section-head h2{
  font:600 22px var(--serif);
  font-style:normal;
  letter-spacing:.1em;
  text-transform:uppercase
}
.section-head::before{content:'';flex:none;width:9px;height:9px;background:var(--gold);transform:rotate(45deg)}
.section-head .sh-line{display:block;flex:1;height:1px;background:linear-gradient(90deg,var(--gold-dim),transparent)}
.section-head .sh-count{font-size:10.5px;letter-spacing:.2em;text-transform:uppercase;color:var(--gold);white-space:nowrap;padding:7px 14px;border:1px solid var(--gold-dim);border-radius:100px}

.pagination-wrap{
  flex-direction:column;
  align-items:center;
  gap:16px;
  padding:10px 16px 80px
}
.pagination{display:flex;align-items:center;gap:6px;padding:6px;border:1px solid var(--border);border-radius:100px;background:#12100b}
.page-btn{font:500 13px 'Jost',sans-serif;min-width:40px;height:40px;border-radius:100px;border:1px solid transparent;background:none;color:var(--muted);cursor:pointer}
.page-btn.active{background:linear-gradient(180deg,#e6c777,#b8903a);color:#1a1400;font-weight:600}
.page-btn:disabled{opacity:.3}

#toast{
  border-radius:100px;
  background:#17130c;
  transform:translateY(20px);
  visibility:hidden
}
#toast.show{transform:none;visibility:visible}

footer{
  position:relative;
  z-index:1;
  background:#050403;
  color:rgba(240,234,216,.65);
  border-top:1px solid var(--gold-dim);
  padding:44px 32px 36px
}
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

#sidebarOverlay,#sidebar,.mode-note{display:none!important}
.filter-bar{margin:26px 0 28px}
html{overflow-x:clip}

@media(max-width:900px){
  .header-inner{padding:0 16px;height:68px}
  .filter-bar{top:69px}
}
@media(max-width:640px){
  .top-strip{letter-spacing:.2em;font-size:9.5px}
  .top-strip .ts-extra{display:none}
  .header-inner{padding:0 14px;height:64px}
  .header-left{gap:10px}
  #sidebarToggle{width:40px;height:40px}
  .brand-icon{width:34px;height:34px}
  .brand-name{font-size:15px}
  .brand-name .bn-cafe{font-size:17px}
  .header-home-link{display:none}
  .header-cart-pill{width:44px;height:44px;padding:0;justify-content:center}
  .header-cart-pill .cart-label{display:none}
  .header-cart-count{position:absolute;top:-6px;right:-6px;min-width:20px;height:20px;border-radius:10px;font-size:10.5px;padding:0 5px}
  .mhead{padding:26px 24px 0}
  .mhead .crumbs{gap:8px;font-size:9.5px;letter-spacing:.12em;margin-bottom:18px}
  .crumbs li+li::before{width:12px;margin-right:8px}
  .mframe{padding:0}
  .mframe .pilaster{width:14px;margin:0 4px}
  .mcore{padding:30px 10px 26px}
  .mcore p br{display:none}
  .filter-bar{justify-content:flex-start;padding:10px 12px;margin:18px 0 22px}
  .filter-track{margin:0 auto}
  .filter-btn{padding:9px 16px;font-size:11px}
  .section-head{gap:12px}
  .section-head h2{font-size:17px}
  .pagination-wrap{padding-bottom:60px}
  #toast{left:16px;right:16px;bottom:18px;max-width:none}
  .footer-main{padding:28px 18px}
  .footer-bottom{justify-content:center;text-align:center}
}
@media(max-width:420px){
  .header-inner{padding:0 12px;height:60px}
  .brand-icon{width:32px;height:32px}
  .brand-name{font-size:16.5px}
  .header-cart-pill{width:40px;height:40px}
}

#mainNav{display:flex;align-items:center;gap:4px}
#mainNav a{
  position:relative;
  font:500 12px 'Jost',sans-serif;
  letter-spacing:.14em;
  text-transform:uppercase;
  color:var(--muted);
  text-decoration:none;
  padding:8px 14px;
  transition:color .2s
}
#mainNav>a::after{
  content:'';
  position:absolute;
  left:14px;
  right:14px;
  bottom:2px;
  height:1px;
  background:var(--gold);
  transform:scaleX(0);
  transform-origin:left;
  transition:transform .35s var(--ease)
}
#mainNav a:hover,#mainNav a.active{color:var(--gold)}
#mainNav>a:hover::after,#mainNav>a.active::after{transform:scaleX(1)}
.mobile-only{display:none}
.nav-toggle{
  display:none;
  position:relative;
  flex:none;
  width:44px;
  height:44px;
  border:1px solid var(--border);
  border-radius:50%;
  background:rgba(201,168,76,.06);
  cursor:pointer
}
.nav-toggle span{
  position:absolute;
  left:12px;
  right:12px;
  height:1.5px;
  background:var(--gold);
  transition:transform .3s var(--ease),opacity .2s
}
.nav-toggle span:nth-child(1){top:15px}
.nav-toggle span:nth-child(2){top:21px}
.nav-toggle span:nth-child(3){top:27px}
header.nav-open .nav-toggle span:nth-child(1){transform:translateY(6px) rotate(45deg)}
header.nav-open .nav-toggle span:nth-child(2){opacity:0}
header.nav-open .nav-toggle span:nth-child(3){transform:translateY(-6px) rotate(-45deg)}

@media(max-width:900px){
  .nav-toggle{display:block}
  #mainNav{
    position:absolute;
    top:100%;
    left:0;
    right:0;
    flex-direction:column;
    align-items:stretch;
    gap:0;
    padding:6px 18px 18px;
    background:#0a0907;
    border-bottom:1px solid var(--border);
    max-height:calc(100vh - 68px);
    max-height:calc(100dvh - 68px);
    overflow-y:auto;
    opacity:0;
    visibility:hidden;
    transform:translateY(-8px);
    transition:opacity .25s,transform .25s,visibility 0s .25s
  }
  header.nav-open #mainNav{opacity:1;visibility:visible;transform:none;transition:opacity .25s,transform .25s}
  #mainNav>a{display:block;padding:15px 6px;border-bottom:1px solid rgba(201,168,76,.12)}
  #mainNav>a.mobile-only{display:block}
  #mainNav>a::after{display:none}
  .filter-bar{top:69px}
}
@media(max-width:560px){
  .nav-toggle{width:40px;height:40px}
  .nav-toggle span:nth-child(1){top:13px}
  .nav-toggle span:nth-child(2){top:19px}
  .nav-toggle span:nth-child(3){top:25px}
  .filter-bar{top:63px}
}

/* Exact menu.php header and footer parity */
.top-strip{
  display:flex;
  align-items:center;
  justify-content:center;
  position:relative;
  z-index:101;
  background:#050403;
  color:var(--gold);
  text-align:center;
  padding:9px 16px 7px;
  font-family:var(--serif);
  font-size:10.5px;
  font-weight:500;
  letter-spacing:.36em;
  text-transform:uppercase;
  border-bottom:1px solid var(--gold-dim);
  white-space:nowrap;
  overflow:hidden
}
.top-strip i{
  display:inline-block;
  width:4px;
  height:4px;
  background:var(--gold);
  transform:rotate(45deg);
  margin:0 14px;
  vertical-align:middle;
  opacity:.7
}
header{
  position:sticky;
  top:0;
  z-index:100;
  background:rgba(10,9,7,.95);
  border-bottom:1px solid transparent;
  transition:border-color .3s
}
header.scrolled,header.nav-open{border-bottom-color:var(--border)}
.header-inner{
  max-width:1240px;
  margin:0 auto;
  padding:0 32px;
  height:76px;
  display:flex;
  align-items:center;
  gap:16px
}
.brand{
  display:flex;
  align-items:center;
  gap:13px;
  text-decoration:none;
  min-width:0;
  margin-right:auto
}
.brand-icon{
  flex:none;
  width:40px;
  height:40px;
  border-radius:50%;
  display:flex;
  align-items:center;
  justify-content:center;
  background:linear-gradient(155deg,var(--gold-bright),var(--gold-dim));
  box-shadow:0 4px 16px -4px rgba(201,168,76,.6),inset 0 0 0 3px var(--bg),inset 0 0 0 4px rgba(201,168,76,.55);
  transition:transform .4s var(--ease)
}
.brand:hover .brand-icon{transform:rotate(-14deg)}
.brand-name{
  display:flex;
  align-items:baseline;
  gap:.28em;
  white-space:nowrap;
  line-height:1;
  font-family:var(--serif);
  font-size:20px;
  font-weight:600;
  color:var(--cream);
  letter-spacing:.1em
}
.brand-name .bn-cafe{
  color:var(--gold);
  font-family:var(--disp);
  font-style:italic;
  font-weight:600;
  letter-spacing:.02em;
  font-size:23px
}
#mainNav{display:flex;align-items:center;gap:4px}
#mainNav a,.acct-btn{
  position:relative;
  font:500 12px 'Jost',sans-serif;
  letter-spacing:.14em;
  text-transform:uppercase;
  color:var(--muted);
  text-decoration:none;
  padding:8px 14px;
  background:none;
  border:0;
  cursor:pointer;
  transition:color .2s
}
#mainNav>a::after{
  content:'';
  position:absolute;
  left:14px;
  right:14px;
  bottom:2px;
  height:1px;
  background:var(--gold);
  transform:scaleX(0);
  transform-origin:left;
  transition:transform .35s var(--ease)
}
#mainNav a:hover,.acct-btn:hover{color:var(--cream)}
#mainNav>a:hover::after,#mainNav>a.active::after{transform:scaleX(1)}
#mainNav a.active{color:var(--gold)}
.acct{position:relative}
.acct-btn::after{
  content:'';
  display:inline-block;
  width:5px;
  height:5px;
  margin-left:8px;
  border:solid currentColor;
  border-width:0 1px 1px 0;
  transform:translateY(-2px) rotate(45deg)
}
.acct-menu{
  position:absolute;
  right:0;
  top:calc(100% + 14px);
  min-width:210px;
  padding:8px;
  background:#14110a;
  border:1px solid var(--gold-deep);
  border-radius:14px;
  box-shadow:0 24px 40px -18px #000;
  display:flex;
  flex-direction:column;
  opacity:0;
  visibility:hidden;
  transform:translateY(-6px);
  transition:opacity .2s,transform .2s,visibility 0s .2s
}
.acct.open .acct-menu{
  opacity:1;
  visibility:visible;
  transform:none;
  transition:opacity .2s,transform .2s
}
#mainNav .acct-menu a{padding:11px 12px;border-radius:8px}
#mainNav .acct-menu a:hover{background:rgba(201,168,76,.1)}
.cart-btn{
  display:flex;
  align-items:center;
  gap:10px;
  height:44px;
  margin-left:8px;
  padding:0 7px 0 18px;
  border:1px solid var(--gold-dim);
  border-radius:100px;
  background:rgba(201,168,76,.08);
  color:var(--gold-bright);
  font:600 12px 'Jost',sans-serif;
  letter-spacing:.14em;
  text-transform:uppercase;
  cursor:pointer;
  transition:background .25s,border-color .25s,transform .25s var(--ease)
}
.cart-btn:hover{background:rgba(201,168,76,.18);border-color:var(--gold-bright);transform:translateY(-2px)}
.cart-btn svg{width:18px;height:18px;flex:none}
.cart-count{
  display:grid;
  place-items:center;
  min-width:30px;
  height:30px;
  padding:0 7px;
  border-radius:15px;
  background:linear-gradient(180deg,#f0d78e,#b8903a);
  color:#1a1400;
  font-size:12px;
  letter-spacing:0;
  transition:transform .25s var(--ease)
}
.cart-btn.bump .cart-count{transform:scale(1.25)}
.nav-toggle{
  display:none;
  position:relative;
  flex:none;
  width:44px;
  height:44px;
  border:1px solid var(--border);
  border-radius:50%;
  background:rgba(201,168,76,.06);
  cursor:pointer
}
.nav-toggle span{
  position:absolute;
  left:12px;
  right:12px;
  height:1.5px;
  background:var(--gold);
  transition:transform .3s var(--ease),opacity .2s
}
.nav-toggle span:nth-child(1){top:15px}
.nav-toggle span:nth-child(2){top:21px}
.nav-toggle span:nth-child(3){top:27px}
header.nav-open .nav-toggle span:nth-child(1){transform:translateY(6px) rotate(45deg)}
header.nav-open .nav-toggle span:nth-child(2){opacity:0}
header.nav-open .nav-toggle span:nth-child(3){transform:translateY(-6px) rotate(-45deg)}
footer{
  position:relative;
  z-index:1;
  background:#050403;
  color:rgba(240,234,216,.65);
  border-top:1px solid var(--gold-dim)
}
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
.mobile-only{display:none}

@media(max-width:900px){
  .header-inner{padding:0 16px;height:68px;gap:10px}
  .nav-toggle{display:block}
  #mainNav{
    position:absolute;
    top:100%;
    left:0;
    right:0;
    flex-direction:column;
    align-items:stretch;
    gap:0;
    padding:6px 18px 18px;
    background:#0a0907;
    border-bottom:1px solid var(--border);
    max-height:calc(100vh - 68px);
    max-height:calc(100dvh - 68px);
    overflow-y:auto;
    opacity:0;
    visibility:hidden;
    transform:translateY(-8px);
    transition:opacity .25s,transform .25s,visibility 0s .25s
  }
  header.nav-open #mainNav{opacity:1;visibility:visible;transform:none;transition:opacity .25s,transform .25s}
  #mainNav>a{padding:15px 6px;border-bottom:1px solid rgba(201,168,76,.12)}
  #mainNav>a.mobile-only{display:block}
  #mainNav>a::after{display:none}
  .acct-btn{display:none}
  .acct-menu{position:static;opacity:1;visibility:inherit;transform:none;background:none;border:0;box-shadow:none;padding:0;transition:none}
  .acct.open .acct-menu{visibility:inherit;transition:none}
  #mainNav .acct-menu a{padding:15px 6px;border-radius:0;border-bottom:1px solid rgba(201,168,76,.12)}
  .filter-bar{top:69px}
}
@media(max-width:640px){
  .top-strip{letter-spacing:.2em;font-size:9.5px}
  .top-strip .ts-x{display:none}
  .footer-main{padding:28px 18px}
}
@media(max-width:560px){
  .header-inner{padding:0 12px;height:62px;gap:8px}
  #mainNav{max-height:calc(100dvh - 62px)}
  .brand{gap:9px}
  .brand-icon{width:34px;height:34px}
  .brand-name{font-size:15px;letter-spacing:.06em}
  .brand-name .bn-cafe{font-size:17px}
  .cart-btn{width:40px;height:40px;margin:0;padding:0;justify-content:center;position:relative}
  .cart-label{display:none}
  .cart-count{position:absolute;top:-6px;right:-6px;min-width:20px;height:20px;border-radius:10px;font-size:10.5px;padding:0 5px}
  .nav-toggle{width:40px;height:40px}
  .nav-toggle span:nth-child(1){top:13px}
  .nav-toggle span:nth-child(2){top:19px}
  .nav-toggle span:nth-child(3){top:25px}
  .filter-bar{top:63px}
  .footer-main{padding:28px 18px}
}
@media(max-width:360px){
  .brand-name .bn-cafe{display:none}
}
@media(prefers-reduced-motion:reduce){
  *{transition-duration:.01ms!important;animation-duration:.01ms!important;scroll-behavior:auto!important}
}
</style>
</head>
<body>

<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false"><defs><linearGradient id="tGold" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f0d78e"/><stop offset=".5" stop-color="#c9a84c"/><stop offset="1" stop-color="#7a5f22"/></linearGradient></defs></svg>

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
            <a href="includes/hotel-industry.php" class="mobile-only">Hotel Business</a>
            <?php if ($isLoggedIn): ?>
            <div class="acct" id="acct">
                <button type="button" class="acct-btn" id="acctBtn" aria-expanded="false">Account</button>
                <div class="acct-menu">
                    <a href="profile.php">Profile</a>
                    <a href="dashboard.php">Dashboard</a>
                    <a href="orders.php">My Orders</a>
                    <a href="my-reservations.php">My Reservations</a>
                    <a href="attendance.php">Attendance</a>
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
        <div><h2 id="cpHeading">Reservation Cart</h2><small><?= ucfirst($branch) ?> branch</small></div>
        <button type="button" class="cp-close" id="cartClose" aria-label="Close cart">✕</button>
    </div>
    <div class="cp-body" aria-live="polite">
        <div class="cp-seal"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 7h12l1.2 13H4.8L6 7z"/><path d="M9 10V6a3 3 0 0 1 6 0v4"/></svg><span class="cp-num" id="cpNum" hidden></span></div>
        <div class="cp-title" id="cpTitle">Checking your reservation…</div>
        <p class="cp-text" id="cpText"></p>
    </div>
    <div class="cp-foot">
        <a href="reservation-cart.php" class="cp-btn solid" id="cpView" hidden>View Reservation Cart</a>
        <button type="button" class="cp-btn" id="cpKeep">Keep Browsing</button>
        <a href="order-type.php" class="cp-btn">Change Order Type</a>
        <?php if (!$isLoggedIn): ?><p class="cp-note">New here? <a href="register.php">Create an account</a></p><?php endif; ?>
    </div>
</aside>

<section class="mhead">
    <ol class="crumbs">
        <li><a href="order-type.php">Order Type</a></li>
        <li aria-current="page">Reservation</li>
        <li><a href="reservation-cart.php">Reservation Cart</a></li>
    </ol>
    <div class="frieze"><div class="dentil"></div></div>
    <div class="mframe">
        <div class="pilaster"></div>
        <div class="mcore">
            <div class="hero-eyebrow">Reservation</div>
            <h1>Reserve Your <em>Order</em></h1>
            <div class="orn"><span></span><svg viewBox="-17 -17 34 34"><g data-wreath="12" data-pairs="6"></g></svg><span></span></div>
            <p>Pick your size and how you like it, add Packages Combo, then choose the date and time you'll arrive.<br> You can pay now or pay later.</p>
            <nav class="branch-bar" aria-label="Choose branch">
                <a href="?branch=laguna" class="branch-btn <?= $branch === 'laguna' ? 'active' : '' ?>"><span class="branch-dot"></span>Laguna</a>
                <a href="?branch=manila" class="branch-btn <?= $branch === 'manila' ? 'active' : '' ?>"><span class="branch-dot"></span>Manila</a>
            </nav>
        </div>
        <div class="pilaster"></div>
    </div>
    <div class="mbase"><i></i><i></i><i></i></div>
</section>

<div class="catalog" id="catalog">
<div class="filter-bar">
    <div class="filter-track">
    <?php foreach ($categories as $key => $label): ?>
    <button class="filter-btn <?= $key === 'all' ? 'active' : '' ?>" data-filter="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></button>
    <?php endforeach; ?>
    </div>
</div>

<main class="menu-section">
<?php if (empty($products)): ?>
    <div class="empty-state"><h3>No dishes available yet.</h3><p>Check back soon — the kitchen is preparing something special.</p></div>
<?php else: ?>
    <div class="section-head"><h2 id="shTitle">The Selection</h2><span class="sh-line"></span><span class="sh-count" id="shCount"><?= count($products) ?> items</span></div>
    <div class="menu-grid" id="menuGrid">
    <?php foreach ($products as $row):
        $stock = (int)($row['stock'] ?? 100); $reorder = (int)($row['reorder_level'] ?? 10);
        $pct = max(0, min(100, $stock));
        $isOos = $stock <= 0; $isLow = !$isOos && $stock <= $reorder;
        $cls = $isOos ? 's-red' : ($isLow ? 's-amber' : 's-green');
        $txt = $isOos ? 'Out of stock' : ($isLow ? "Low — {$stock} left" : "{$stock} in stock");
        $cat = strtolower(trim((string)($row['category'] ?? 'mains')));
        $cat = in_array($cat, ['package', 'package combo', 'packages combo'], true) ? 'packages' : str_replace(['-', '_'], ' ', $cat);
        $cat = preg_replace('/\s+/', ' ', $cat);
        $hasSizes = (int)$row['size_count'] > 0;
    ?>
        <div class="menu-card <?= $isOos ? 'out-of-stock' : '' ?>" data-category="<?= htmlspecialchars($cat) ?>" data-stock="<?= $stock ?>">
            <div class="card-img-wrap">
                <?php if ($isOos): ?><div class="oos-badge">Out of Stock</div><?php elseif ($hasSizes): ?><div class="cz-badge">Choose size</div><?php endif; ?>
                <?php if (!empty($row['image'])): ?>
                    <img src="<?= htmlspecialchars($row['image']) ?>" alt="<?= htmlspecialchars($row['name']) ?>" loading="lazy" onerror="this.parentElement.innerHTML='<div class=\'img-placeholder\'><span>No Image</span></div>'">
                <?php else: ?><div class="img-placeholder"><span>No Image</span></div><?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (!empty($row['category'])): ?><div class="card-category"><?= htmlspecialchars($cat === 'packages' ? 'Packages Combo' : $row['category']) ?></div><?php endif; ?>
                <h3 class="card-name"><?= htmlspecialchars($row['name']) ?></h3>
                <p class="card-desc"><?= !empty($row['description']) ? htmlspecialchars($row['description']) : 'A signature dish from our kitchen, prepared fresh to order.' ?></p>
                <div class="stock-wrap">
                    <div class="stock-top"><span class="stock-label">Availability</span><span class="stock-text <?= $cls ?>"><?= $txt ?></span></div>
                    <div class="stock-bar-bg"><div class="stock-bar-fill <?= $cls ?>" style="width:<?= $pct ?>%"></div></div>
                </div>
                <div class="card-footer">
                    <div class="card-price"><?php if ($hasSizes): ?><small>from</small><?php endif; ?><span>₱</span><?= number_format((float)$row['price'], 2) ?></div>
                    <?php if ($isOos): ?>
                        <button class="add-btn" disabled>Unavailable</button>
                    <?php else: ?>
                        <button type="button" class="add-btn" onclick="addToReservation(<?= (int)$row['id'] ?>, this)">Reserve</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
<?php endif; ?>
    <div class="empty-state empty-cat" id="emptyCat" hidden><h3>Nothing here yet.</h3><p>Try another category.</p></div>
</main>

<div class="pagination-wrap" id="paginationWrap" style="display:none"><div class="pagination-info" id="paginationInfo"></div><div class="pagination" id="pagination"></div></div>
</div>

<div id="toast"><svg class="t-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg><span id="toastMsg">Added to your reservation!</span></div>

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
                <a href="includes/hotel-industry.php">Hotel Business</a>
            </div>
        </div>
        <div class="footer-bottom">
            <span>&copy; 2026 SIPPERÉ Café. All rights reserved.</span>
            <span>Developed by <a class="credit" href="https://www.instagram.com/_theprnx.gvara/" target="_blank" rel="noopener noreferrer">Prince Edward Guevara</a></span>
        </div>
    </div>
</footer>

<!-- Customization modal (size / hot-iced / sugar / add-ons / note / qty / order type) -->
<?php $czMode = 'res'; include 'customize-modal.inc.php'; ?>

<script>
/* Laurel wreath generator */
(function(){
    var NS='http://www.w3.org/2000/svg';
    function el(n,a){var e=document.createElementNS(NS,n);for(var k in a)e.setAttribute(k,a[k]);return e}
    function wreath(g,R,pairs){
        var rx=R*.23, ry=R*.095;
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
                    var holder=el('g',{transform:'translate('+cx.toFixed(2)+' '+cy.toFixed(2)+') rotate('+(tan+o*s*34).toFixed(1)+')'});
                    holder.appendChild(el('ellipse',{cx:0,cy:0,rx:rx.toFixed(2),ry:ry.toFixed(2),fill:'url(#tGold)'}));
                    g.appendChild(holder);
                });
            }
            g.appendChild(el('circle',{cx:(s*R*Math.sin(.2)).toFixed(2),cy:(R*Math.cos(.2)+R*.1).toFixed(2),r:(R*.07).toFixed(2),fill:'#e6c777'}));
        });
    }
    document.querySelectorAll('[data-wreath]').forEach(function(g){wreath(g,parseFloat(g.getAttribute('data-wreath')),parseInt(g.getAttribute('data-pairs'),10)||7)});
})();

/* Header scroll / navigation */
(function(){
    var header=document.getElementById('acnHeader'),tg=document.getElementById('navToggle'),acct=document.getElementById('acct'),ab=document.getElementById('acctBtn');
    function setNav(o){header.classList.toggle('nav-open',o);tg.setAttribute('aria-expanded',String(o))}
    function setAcct(o){if(!acct)return;acct.classList.toggle('open',o);ab.setAttribute('aria-expanded',String(o))}
    tg.addEventListener('click',function(){setNav(!header.classList.contains('nav-open'))});
    if(ab)ab.addEventListener('click',function(){setAcct(!acct.classList.contains('open'))});
    document.addEventListener('click',function(e){
        if(!header.contains(e.target))setNav(false);
        if(acct&&!acct.contains(e.target))setAcct(false);
    });
    document.addEventListener('keydown',function(e){if(e.key==='Escape'){setNav(false);setAcct(false)}});
    window.addEventListener('resize',function(){if(window.innerWidth>900)setNav(false)});
    window.addEventListener('scroll',function(){header.classList.toggle('scrolled',window.scrollY>30)},{passive:true});
})();

// Grid + pagination
var ITEMS_PER_PAGE=6,currentPage=1,currentFilter='all';
var allCards=Array.prototype.slice.call(document.querySelectorAll('.menu-card')),grid=document.getElementById('menuGrid');
function normalizeCategory(category){
    var cat=String(category||'').toLowerCase().trim().replace(/[_-]+/g,' ').replace(/\s+/g,' ');
    if(cat==='package'||cat==='package combo'||cat==='packages combo')return 'packages';
    return cat;
}
allCards.forEach(function(card){card.dataset.category=normalizeCategory(card.dataset.category)});
document.querySelectorAll('.filter-btn').forEach(function(btn){btn.dataset.filter=normalizeCategory(btn.dataset.filter)});
function renderGrid(animate){
    if(!grid)return;
    var filtered=currentFilter==='all'?allCards:allCards.filter(function(c){return c.dataset.category===currentFilter});
    var totalItems=filtered.length,totalPages=Math.max(1,Math.ceil(totalItems/ITEMS_PER_PAGE));
    if(currentPage>totalPages)currentPage=totalPages;
    var start=(currentPage-1)*ITEMS_PER_PAGE,end=start+ITEMS_PER_PAGE,pageCards=filtered.slice(start,end);
    function show(){applyVis(allCards,pageCards);grid.classList.remove('fading');pageCards.forEach(function(c,i){setTimeout(function(){c.classList.add('visible')},i*60)})}
    if(animate){grid.classList.add('fading');setTimeout(show,250)}else show();
    document.getElementById('emptyCat').hidden=totalItems>0;
    var tab=document.querySelector('.filter-btn.active'),title=document.getElementById('shTitle');
    if(title&&tab)title.textContent=currentFilter==='all'?'The Selection':tab.textContent;
    var sc=document.getElementById('shCount');if(sc)sc.textContent=totalItems+(totalItems===1?' item':' items');
    renderPagUI(totalItems,totalPages,start,end);
}
function applyVis(all,pageCards){all.forEach(function(c){c.classList.remove('visible');c.style.display='none'});pageCards.forEach(function(c){c.style.display=''})}
function mkBtn(label,disabled,active){var b=document.createElement('button');b.className='page-btn'+(active?' active':'');b.textContent=label;b.disabled=!!disabled;return b}
function scrollUp(){document.querySelector('.filter-bar').scrollIntoView({behavior:'smooth',block:'start'})}
function renderPagUI(totalItems,totalPages,start,end){
    var wrap=document.getElementById('paginationWrap'),info=document.getElementById('paginationInfo'),pg=document.getElementById('pagination');
    wrap.style.display=totalPages<=1?'none':'flex';
    info.textContent=totalItems?('Showing '+(start+1)+'–'+Math.min(end,totalItems)+' of '+totalItems+' items'):'No items in this category yet';
    pg.innerHTML='';
    var prev=mkBtn('←',currentPage===1);prev.addEventListener('click',function(){currentPage--;renderGrid(true);scrollUp()});pg.appendChild(prev);
    for(var i=1;i<=totalPages;i++){
        if(totalPages>7&&i>2&&i<totalPages-1&&Math.abs(i-currentPage)>1){if(i===3||i===totalPages-2){var el=document.createElement('span');el.className='page-ellipsis';el.textContent='…';pg.appendChild(el)}continue}
        (function(n){var b=mkBtn(n,false,n===currentPage);b.addEventListener('click',function(){currentPage=n;renderGrid(true);scrollUp()});pg.appendChild(b)})(i);
    }
    var next=mkBtn('→',currentPage===totalPages);next.addEventListener('click',function(){currentPage++;renderGrid(true);scrollUp()});pg.appendChild(next);
}
document.querySelectorAll('.filter-btn').forEach(function(btn){btn.addEventListener('click',function(){
    document.querySelectorAll('.filter-btn').forEach(function(b){b.classList.remove('active')});
    btn.classList.add('active');currentFilter=btn.dataset.filter;currentPage=1;renderGrid(true);
})});

// Reservation cart badge + slide-out panel
(function(){
    var body=document.body,open=document.getElementById('cartOpen'),close=document.getElementById('cartClose'),panel=document.getElementById('cartPanel');
    var badge=document.getElementById('cartCount'),num=document.getElementById('cpNum'),title=document.getElementById('cpTitle'),text=document.getElementById('cpText'),view=document.getElementById('cpView');
    function show(c){
        if(badge.textContent!==String(c)){open.classList.add('bump');setTimeout(function(){open.classList.remove('bump')},300)}
        badge.textContent=c;
        open.setAttribute('aria-label','Reservation cart, '+c+(c===1?' item':' items'));
        num.textContent=c;num.hidden=c<1;view.hidden=c<1;
        title.textContent=c<1?'Your reservation cart is empty':c+(c===1?' item':' items')+' reserved';
        text.textContent=c<1?'Choose a dish, then set your date and time in the reservation cart.':'Review your picks and choose a date and time when you are ready.';
    }
    function load(){
        fetch('reservation_handler.php?action=count',{credentials:'same-origin'})
            .then(function(r){if(!r.ok)throw new Error();return r.json()})
            .then(function(d){show(Number(d.count)||0)})
            .catch(function(){num.hidden=true;view.hidden=false;title.textContent='Reservation cart unavailable';text.textContent='You can still open the reservation cart below.'});
    }
    function set(o){body.classList.toggle('cart-open',o);if(o){load();close.focus()}else open.focus()}
    open.addEventListener('click',function(){set(true)});
    close.addEventListener('click',function(){set(false)});
    document.getElementById('cartShade').addEventListener('click',function(){set(false)});
    document.getElementById('cpKeep').addEventListener('click',function(){set(false)});
    document.addEventListener('keydown',function(e){
        if(!body.classList.contains('cart-open'))return;
        if(e.key==='Escape')set(false);
        if(e.key==='Tab'){
            var f=Array.prototype.filter.call(panel.querySelectorAll('a,button'),function(x){return !x.hidden});
            var first=f[0],last=f[f.length-1];
            if(e.shiftKey&&document.activeElement===first){e.preventDefault();last.focus()}
            else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first.focus()}
        }
    });
    window.setCartCount=show;
    load();
})();

// "Reserve" -> customization modal FIRST, cart only after confirming in the modal
function addToReservation(id,btn){
    var card=btn.closest('.menu-card');
    openCustomize(id,{onAdded:function(d){
        setCartCount(d.count||0);
        var stock=Math.max(0,d.stock);
        card.dataset.stock=stock;updateStockUI(card,stock);
        if(stock<=0){btn.disabled=true;btn.textContent='Unavailable'}
        else{btn.classList.add('added');btn.textContent='Added ✓';setTimeout(function(){btn.classList.remove('added');btn.textContent='Reserve'},1400)}
        showToast('Added to your reservation!',false);
    }});
}
function updateStockUI(card,stock){
    var reorder=10,pct=Math.max(0,Math.min(100,stock)),isOos=stock<=0,isLow=!isOos&&stock<=reorder;
    var cls=isOos?'s-red':(isLow?'s-amber':'s-green'),txt=isOos?'Out of stock':(isLow?'Low — '+stock+' left':stock+' in stock');
    var fill=card.querySelector('.stock-bar-fill'),stxt=card.querySelector('.stock-text');
    if(fill){fill.style.width=pct+'%';fill.className='stock-bar-fill '+cls}
    if(stxt){stxt.textContent=txt;stxt.className='stock-text '+cls}
    if(isOos){card.classList.add('out-of-stock');var iw=card.querySelector('.card-img-wrap');if(iw&&!iw.querySelector('.oos-badge')){var b=document.createElement('div');b.className='oos-badge';b.textContent='Out of Stock';iw.appendChild(b)}}
}
var toastTimer;
function showToast(msg,isError){var t=document.getElementById('toast');document.getElementById('toastMsg').textContent=msg;t.className=isError?'error':'';t.classList.add('show');clearTimeout(toastTimer);toastTimer=setTimeout(function(){t.classList.remove('show')},2500)}

renderGrid(false);
</script>
</body>
</html>