<?php
/**
 * admin-layout.php — shared page shell (sidebar + topbar + base styles + JS helpers).
 *
 * Gamit sa mga page na ito:  admin-inventory, admin-lowstock-alerts,
 * admin-stock-movements, admin-sales-summary.
 *
 *     include 'admin-config.php';
 *     requireAdmin();
 *     require_once __DIR__ . '/admin-layout.php';
 *
 *     adminPageStart('Page title', 'Small label', '<style>…page css…</style>', '<topbar right html>');
 *     …content…
 *     adminPageEnd();
 *     <script>…page js (puwedeng gumamit ng window.AD)…</script>
 *     </body></html>
 *
 * Ang sidebar menu ay galing sa admin-nav.php at features-menu.php.
 */
if (!function_exists('adminPageStart')) {

function adminPageStart(string $title, string $eyebrow = 'Reports', string $headExtra = '', string $topRight = ''): void
{
    global $conn;   // kailangan ng admin-nav.php at features-menu.php
    $t    = htmlspecialchars($title, ENT_QUOTES);
    $eb   = htmlspecialchars($eyebrow, ENT_QUOTES);
    $user = htmlspecialchars((string)($_SESSION['admin']['username'] ?? ''), ENT_QUOTES);
    ?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title><?= $t ?> — SIPPERÉ Café</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,600;0,700;1,400&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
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
        --card2:#1f1f1a;
        --border:#2c2c24;
        --gold:#c9a84c;
        --gold-dim:#8a6f2e;
        --gold-pale:rgba(201,168,76,0.08);
        --green:#4a7a3a;
        --green-lt:#6aaa52;
        --cream:#f0ead8;
        --muted:#6b6b58;
        --text:#e8e4d8;
        --red:#c0392b;
        --red-lt:#e05a5a;
        --red-pale:rgba(192,57,43,0.1);
        --amber:#d4820a;
        --amber-pale:rgba(212,130,10,0.1);
        --blue:#60a5fa;
        --blue-pale:rgba(59,130,246,0.1);
        --sidebar-w:240px

    }

    html {

        scroll-behavior:smooth

    }

    body {

        font-family:'Jost',sans-serif;
        background:var(--bg);
        color:var(--text);
        min-height:100vh;
        display:flex;
        overflow-x:hidden

    }

    body::before {

        content:'';
        position:fixed;
        inset:0;
        background:radial-gradient(ellipse 60% 40% at 15% 0%,rgba(192,57,43,0.04) 0%,transparent 60%),radial-gradient(ellipse 50% 60% at 85% 100%,rgba(201,168,76,0.05) 0%,transparent 60%);
        pointer-events:none;
        z-index:0

    }

    button,a,.chip {

        touch-action:manipulation;
        -webkit-tap-highlight-color:transparent

    }

    /* ══ SIDEBAR ══ */

    #sidebar {

        position:fixed;
        top:0;
        left:0;
        height:100vh;
        height:100dvh;
        width:var(--sidebar-w);
        background:var(--surface);
        border-right:1px solid var(--border);
        display:flex;
        flex-direction:column;
        z-index:100;
        overflow:hidden;
        transition:transform .3s ease,visibility 0s

    }

    .sb-brand {

        display:flex;
        align-items:center;
        gap:12px;
        padding:20px 16px 18px;
        border-bottom:1px solid var(--border);
        min-height:72px

    }

    .sb-icon {

        width:36px;
        height:36px;
        border:1px solid rgba(192,57,43,0.4);
        border-radius:50%;
        display:flex;
        align-items:center;
        justify-content:center;
        flex-shrink:0

    }

    .sb-title {

        font-family:'Cormorant Garamond',serif;
        font-size:16px;
        font-weight:600;
        color:var(--cream)

    }

    .sb-title span {

        color:var(--red-lt)

    }

    .sb-sub {

        font-size:10px;
        letter-spacing:0.14em;
        text-transform:uppercase;
        color:var(--muted);
        margin-top:2px

    }

    .sb-nav {

        flex:1;
        min-height:0;
        padding:14px 10px;
        display:flex;
        flex-direction:column;
        gap:2px;
        overflow-y:auto

    }

    .sb-nav>* {

        flex-shrink:0

    }

    .sb-nav-label {

        font-size:9px;
        letter-spacing:0.2em;
        text-transform:uppercase;
        color:var(--muted);
        padding:10px 10px 4px

    }

    .nav-item {

        display:flex;
        align-items:center;
        gap:12px;
        padding:11px 12px;
        border-radius:6px;
        text-decoration:none;
        color:var(--muted);
        font-size:13.5px;
        font-weight:400;
        transition:background 0.18s,color 0.18s;
        white-space:nowrap

    }

    .nav-item:hover {

        background:rgba(255,255,255,0.04);
        color:var(--text)

    }

    .nav-item.active {

        background:rgba(192,57,43,0.1);
        color:var(--red-lt)

    }

    .nav-icon {

        width:20px;
        height:20px;
        display:flex;
        align-items:center;
        justify-content:center;
        flex-shrink:0

    }

    .nav-badge {

        margin-left:auto;
        background:var(--red);
        color:#fff;
        border-radius:10px;
        padding:1px 7px;
        font-size:10px

    }

    .nav-toggle {

        width:100%;
        background:none;
        border:none;
        font-family:'Jost',sans-serif;
        cursor:pointer;
        text-align:left

    }

    .nav-chevron {

        margin-left:auto;
        display:flex;
        transition:transform 0.3s ease

    }

    .nav-group.open > .nav-toggle .nav-chevron {

        transform:rotate(180deg)

    }

    .nav-group.open > .nav-toggle {

        color:var(--text)

    }

    .nav-group.has-active > .nav-toggle {

        color:var(--red-lt)

    }

    .nav-sub {

        display:grid;
        grid-template-rows:0fr;
        transition:grid-template-rows 0.35s ease

    }

    .nav-group.open > .nav-sub {

        grid-template-rows:1fr

    }

    .nav-sub-inner {

        overflow:hidden;
        min-height:0;
        display:flex;
        flex-direction:column;
        gap:2px;
        margin-left:22px;
        border-left:1px solid var(--border);
        visibility:hidden;
        opacity:0;
        transition:opacity 0.3s ease, visibility 0.35s

    }

    .nav-group.open > .nav-sub > .nav-sub-inner {

        visibility:visible;
        opacity:1

    }

    .nav-sub .nav-item {

        padding:9px 12px 9px 18px;
        font-size:13px

    }

    .nav-sub .nav-icon {

        width:18px;
        height:18px

    }

    .nav-sub .nav-icon svg {

        width:15px;
        height:15px

    }

    .nav-group.open > .nav-toggle .nav-badge {

        display:none

    }

    .sb-footer {

        padding:10px;
        border-top:1px solid var(--border)

    }

    .nav-item.logout {

        color:var(--red-lt)

    }

    .nav-item.logout:hover {

        background:rgba(224,90,90,0.08)

    }

    /* manipis at halos hindi nakikitang scrollbar sa sidebar */

    .sb-nav {

        scrollbar-width:thin;
        scrollbar-color:transparent transparent;
        transition:scrollbar-color .3s

    }

    .sb-nav:hover {

        scrollbar-color:rgba(255,255,255,0.12) transparent

    }

    .sb-nav::-webkit-scrollbar {

        width:4px

    }

    .sb-nav::-webkit-scrollbar-track {

        background:transparent

    }

    .sb-nav::-webkit-scrollbar-thumb {

        background:transparent;
        border-radius:4px

    }

    .sb-nav:hover::-webkit-scrollbar-thumb {

        background:rgba(255,255,255,0.12)

    }

    .sb-nav::-webkit-scrollbar-thumb:hover {

        background:rgba(224,90,90,0.5)

    }

    /* ══ SHELL ══ */

    #mainContent {

        margin-left:var(--sidebar-w);
        flex:1;
        min-width:0;
        position:relative;
        z-index:1;
        display:flex;
        flex-direction:column

    }

    .topbar {

        position:sticky;
        top:0;
        z-index:100;
        background:rgba(11,11,9,0.9);
        backdrop-filter:blur(20px);
        border-bottom:1px solid var(--border);
        padding:0 32px;
        height:64px;
        display:flex;
        align-items:center;
        justify-content:space-between;
        gap:12px;
        flex-shrink:0

    }

    .topbar-left {

        display:flex;
        align-items:center;
        gap:12px;
        min-width:0

    }

    .topbar-left > div {

        min-width:0

    }

    .topbar-sub {

        font-size:10px;
        letter-spacing:0.2em;
        text-transform:uppercase;
        color:var(--red-lt)

    }

    .topbar-title {

        font-family:'Cormorant Garamond',serif;
        font-size:22px;
        font-weight:600;
        color:var(--cream);
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis

    }

    .topbar-right {

        display:flex;
        align-items:center;
        gap:10px;
        flex-shrink:0

    }

    .topbar-user {

        font-size:12.5px;
        color:var(--muted)

    }

    .topbar-user span {

        color:var(--gold);
        font-weight:500

    }

    .topbar-period {

        display:inline-flex;
        align-items:center;
        gap:7px;
        font-size:11px;
        letter-spacing:0.1em;
        text-transform:uppercase;
        color:var(--muted);
        padding:5px 12px;
        border:1px solid var(--border);
        border-radius:20px;
        white-space:nowrap

    }

    .live-dot {

        width:7px;
        height:7px;
        border-radius:50%;
        background:var(--green-lt);
        flex-shrink:0;
        animation:pulse 1.6s ease-in-out infinite

    }

    .live-dot.off {

        background:var(--red);
        animation:none

    }

    @keyframes pulse {

        0% {

            box-shadow:0 0 0 0 rgba(106,170,82,.55)

        }

        70% {

            box-shadow:0 0 0 7px rgba(106,170,82,0)

        }

        100% {

            box-shadow:0 0 0 0 rgba(106,170,82,0)

        }

    }

    .burger {

        display:none;
        width:44px;
        height:44px;
        flex-shrink:0;
        align-items:center;
        justify-content:center;
        background:transparent;
        border:1px solid var(--border);
        border-radius:8px;
        color:var(--cream);
        cursor:pointer;
        margin-left:-6px

    }

    .burger:active {

        background:rgba(255,255,255,.06)

    }

    .nav-scrim {

        display:none

    }

    .page-body {

        padding:28px 32px 60px;
        display:flex;
        flex-direction:column;
        gap:26px;
        max-width:1400px;
        width:100%;
        margin:0 auto;
        min-width:0

    }

    /* ══ COMPONENTS ══ */

    .section-hd {

        display:flex;
        align-items:center;
        gap:10px;
        margin-bottom:14px

    }

    .section-hd-line {

        flex:1;
        height:1px;
        background:linear-gradient(90deg,var(--border),transparent)

    }

    .section-title {

        font-family:'Cormorant Garamond',serif;
        font-size:18px;
        font-weight:600;
        color:var(--cream);
        white-space:nowrap

    }

    .section-meta {

        font-size:11px;
        letter-spacing:.1em;
        text-transform:uppercase;
        color:var(--muted);
        white-space:nowrap

    }

    .kpi-row {

        display:grid;
        grid-template-columns:repeat(3,1fr);
        gap:14px

    }

    @media(min-width:1400px) {

        .kpi-row {

            grid-template-columns:repeat(6,1fr)

        }

    }

    .kpi-row.k4 {

        grid-template-columns:repeat(4,1fr)

    }

    .kpi-row.k5 {

        grid-template-columns:repeat(3,1fr)

    }

    @media(min-width:1400px) {

        .kpi-row.k5 {

            grid-template-columns:repeat(5,1fr)

        }

    }

    .kpi {

        background:var(--card);
        border:1px solid var(--border);
        border-radius:8px;
        padding:16px 18px;
        position:relative;
        overflow:hidden;
        transition:border-color .2s,transform .2s;
        min-width:0

    }

    .kpi::before {

        content:'';
        position:absolute;
        top:0;
        left:0;
        right:0;
        height:2px;
        background:linear-gradient(90deg,var(--gold-dim),transparent)

    }

    .kpi.link {

        cursor:pointer;
        text-decoration:none;
        display:block;
        color:inherit

    }

    .kpi.link:hover {

        border-color:var(--gold-dim);
        transform:translateY(-1px)

    }

    .kpi-l {

        font-size:10.5px;
        letter-spacing:.12em;
        text-transform:uppercase;
        color:var(--muted)

    }

    .kpi-v {

        font-family:'Cormorant Garamond',serif;
        font-size:32px;
        font-weight:700;
        color:var(--cream);
        line-height:1.1;
        margin-top:6px;
        overflow-wrap:anywhere;
        font-variant-numeric:lining-nums

    }

    .kpi-s {

        font-size:11px;
        color:var(--muted);
        margin-top:3px

    }

    .kpi.gold .kpi-v {

        color:var(--gold)

    }

    .kpi.amber {

        border-color:rgba(212,130,10,.45)

    }

    .kpi.amber::before {

        background:linear-gradient(90deg,var(--amber),transparent)

    }

    .kpi.amber .kpi-v {

        color:var(--amber)

    }

    .kpi.red {

        border-color:rgba(192,57,43,.55)

    }

    .kpi.red::before {

        background:linear-gradient(90deg,var(--red),transparent)

    }

    .kpi.red .kpi-v {

        color:var(--red-lt)

    }

    .panel {

        background:var(--card);
        border:1px solid var(--border);
        border-radius:8px;
        padding:18px 20px;
        position:relative;
        overflow:hidden;
        min-width:0

    }

    .panel::before {

        content:'';
        position:absolute;
        top:0;
        left:0;
        right:0;
        height:2px;
        background:linear-gradient(90deg,var(--gold-dim),transparent)

    }

    .panel-hd {

        display:flex;
        align-items:center;
        justify-content:space-between;
        gap:10px;
        margin-bottom:14px;
        flex-wrap:wrap

    }

    .panel h4 {

        font-size:11px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--muted);
        font-weight:500

    }

    .grid-a {

        display:grid;
        grid-template-columns:1.7fr 1fr;
        gap:14px

    }

    .grid-b {

        display:grid;
        grid-template-columns:1fr 1fr;
        gap:14px

    }

    .empty-mini {

        font-size:12.5px;
        color:var(--muted);
        padding:18px 0;
        text-align:center

    }

    .sub {

        font-size:11px;
        color:var(--muted);
        margin-top:1px

    }

    .delta {

        display:inline-flex;
        align-items:center;
        gap:4px;
        padding:3px 9px;
        border-radius:20px;
        font-size:11.5px;
        font-weight:600;
        white-space:nowrap

    }

    .delta.up {

        background:rgba(106,170,82,.16);
        color:#85c76c

    }

    .delta.down {

        background:rgba(224,90,90,.16);
        color:#ff7b72

    }

    .delta.flat {

        background:rgba(255,255,255,.07);
        color:#a8a892

    }

    /* toolbar / inputs / chips */

    .toolbar {

        display:flex;
        gap:10px;
        flex-wrap:wrap;
        align-items:center;
        margin-bottom:12px

    }

    .search {

        flex:1 1 240px;
        min-width:0;
        position:relative

    }

    .search svg {

        position:absolute;
        left:12px;
        top:50%;
        transform:translateY(-50%);
        color:var(--muted);
        pointer-events:none

    }

    .search input {

        padding-left:36px

    }

    .fi {

        background:var(--surface);
        border:1px solid var(--border);
        border-radius:6px;
        color:var(--cream);
        font-family:'Jost',sans-serif;
        font-size:13px;
        padding:10px 12px;
        outline:none;
        width:100%;
        transition:border-color .2s;
        min-width:0

    }

    .fi:focus {

        border-color:var(--gold-dim)

    }

    select.fi {

        width:auto;
        cursor:pointer

    }

    input[type=date].fi {

        color-scheme:dark;
        width:auto

    }

    .chips {

        display:flex;
        gap:6px;
        flex-wrap:wrap

    }

    .chip {

        padding:8px 13px;
        border-radius:20px;
        border:1px solid var(--border);
        background:transparent;
        color:var(--muted);
        font-family:'Jost',sans-serif;
        font-size:12px;
        font-weight:500;
        cursor:pointer;
        transition:all .18s;
        white-space:nowrap

    }

    .chip:hover {

        color:var(--text);
        border-color:var(--gold-dim)

    }

    .chip.on {

        background:var(--gold-pale);
        border-color:var(--gold);
        color:var(--gold)

    }

    .chip em {

        font-style:normal;
        opacity:.7;
        margin-left:5px;
        font-size:11px

    }

    .chip.s-out.on {

        background:var(--red-pale);
        border-color:var(--red);
        color:var(--red-lt)

    }

    .chip.s-low.on,.chip.s-critical.on {

        background:var(--amber-pale);
        border-color:var(--amber);
        color:var(--amber)

    }

    .filter-bar {

        background:var(--card);
        border:1px solid var(--border);
        border-radius:8px;
        padding:14px 16px;
        display:flex;
        align-items:flex-end;
        gap:12px;
        flex-wrap:wrap;
        margin-bottom:12px

    }

    .fgrp {

        display:flex;
        flex-direction:column;
        gap:5px;
        min-width:0

    }

    .fgrp label {

        font-size:10px;
        letter-spacing:.12em;
        text-transform:uppercase;
        color:var(--muted)

    }

    .fgrp select.fi,.fgrp input.fi {

        min-width:140px

    }

    .fspacer {

        flex:1

    }

    .btn-ghost {

        display:inline-flex;
        align-items:center;
        gap:7px;
        padding:10px 14px;
        border-radius:6px;
        border:1px solid var(--border);
        background:transparent;
        color:var(--muted);
        font-family:'Jost',sans-serif;
        font-size:12px;
        font-weight:500;
        letter-spacing:.05em;
        text-transform:uppercase;
        cursor:pointer;
        text-decoration:none;
        transition:all .18s;
        white-space:nowrap

    }

    .btn-ghost:hover {

        border-color:var(--gold-dim);
        color:var(--gold)

    }

    .btn {

        display:inline-flex;
        align-items:center;
        justify-content:center;
        gap:6px;
        padding:10px 20px;
        border-radius:6px;
        font-family:'Jost',sans-serif;
        font-size:12.5px;
        font-weight:600;
        letter-spacing:0.06em;
        text-transform:uppercase;
        cursor:pointer;
        border:none

    }

    .btn-green {

        background:var(--green);
        color:#fff

    }

    .btn-green:hover {

        background:var(--green-lt)

    }

    .btn-green:disabled {

        opacity:0.45;
        cursor:not-allowed

    }

    .btn-muted {

        background:transparent;
        border:1px solid var(--border);
        color:var(--muted)

    }

    .btn-muted:hover {

        border-color:var(--gold-dim);
        color:var(--gold)

    }

    .mini-btn {

        padding:6px 12px;
        border-radius:4px;
        border:1px solid var(--gold-dim);
        background:rgba(201,168,76,.08);
        color:var(--gold);
        font-family:'Jost',sans-serif;
        font-size:11px;
        font-weight:600;
        letter-spacing:.06em;
        text-transform:uppercase;
        cursor:pointer;
        white-space:nowrap;
        transition:background .18s

    }

    .mini-btn:hover {

        background:rgba(201,168,76,.2)

    }

    .mini-btn:disabled {

        opacity:.5;
        cursor:wait

    }

    /* tables */

    .table-card {

        background:var(--card);
        border:1px solid var(--border);
        border-radius:8px;
        overflow-x:auto

    }

    table {

        width:100%;
        border-collapse:collapse

    }

    thead th {

        font-size:10px;
        letter-spacing:0.14em;
        text-transform:uppercase;
        color:var(--muted);
        padding:11px 16px;
        text-align:left;
        border-bottom:1px solid var(--border);
        font-weight:500;
        white-space:nowrap;
        background:var(--card2)

    }

    tbody td {

        padding:12px 16px;
        font-size:13px;
        border-bottom:1px solid rgba(44,44,36,0.5);
        vertical-align:middle

    }

    tbody tr:last-child td {

        border-bottom:none

    }

    tbody tr:hover {

        background:rgba(255,255,255,0.02)

    }

    tfoot td {

        padding:12px 16px;
        font-size:13px;
        font-weight:600;
        color:var(--cream);
        border-top:1px solid var(--border);
        background:var(--card2)

    }

    .empty-row td {

        text-align:center;
        color:var(--muted);
        padding:36px 16px;
        font-size:13px

    }

    .pname {

        font-weight:500;
        color:var(--cream);
        min-width:130px

    }

    .pcat {

        font-size:11.5px;
        color:var(--muted);
        margin-top:1px

    }

    .branch-pill {

        display:inline-flex;
        padding:3px 8px;
        border-radius:3px;
        font-size:9.5px;
        font-weight:600;
        letter-spacing:0.08em;
        text-transform:uppercase;
        background:rgba(255,255,255,.05);
        color:var(--muted)

    }

    .branch-pill.laguna {

        background:rgba(74,122,58,0.12);
        color:var(--green-lt)

    }

    .branch-pill.manila {

        background:rgba(201,168,76,0.1);
        color:var(--gold)

    }

    .pill {

        display:inline-flex;
        padding:3px 9px;
        border-radius:3px;
        font-size:10px;
        font-weight:700;
        letter-spacing:.08em;
        text-transform:uppercase;
        white-space:nowrap;
        background:rgba(255,255,255,.06);
        color:var(--muted)

    }

    .pill.good {

        background:rgba(74,122,58,0.14);
        color:var(--green-lt)

    }

    .pill.warn {

        background:var(--amber-pale);
        color:var(--amber)

    }

    .pill.bad {

        background:var(--red-pale);
        color:var(--red-lt)

    }

    .pill.info {

        background:var(--blue-pale);
        color:var(--blue)

    }

    .pill.gold {

        background:rgba(201,168,76,0.12);
        color:var(--gold)

    }

    .table-foot {

        display:flex;
        justify-content:space-between;
        gap:10px;
        flex-wrap:wrap;
        font-size:11.5px;
        color:var(--muted);
        margin-top:10px

    }

    /* pager */

    .pager {

        display:flex;
        align-items:center;
        justify-content:space-between;
        gap:10px;
        flex-wrap:wrap;
        margin-top:12px

    }

    .pager:empty {

        display:none

    }

    .pg-info {

        font-size:12px;
        color:var(--muted)

    }

    .pg-btns {

        display:flex;
        gap:6px;
        align-items:center;
        flex-wrap:wrap

    }

    .pg {

        min-width:36px;
        height:36px;
        padding:0 10px;
        border-radius:6px;
        border:1px solid var(--border);
        background:transparent;
        color:var(--muted);
        font-family:'Jost',sans-serif;
        font-size:13px;
        font-weight:500;
        cursor:pointer;
        transition:all .18s

    }

    .pg:hover:not(:disabled) {

        border-color:var(--gold-dim);
        color:var(--gold)

    }

    .pg.on {

        background:var(--gold-pale);
        border-color:var(--gold);
        color:var(--gold)

    }

    .pg:disabled {

        opacity:.35;
        cursor:not-allowed

    }

    .pg-dots {

        color:var(--muted);
        padding:0 2px

    }

    /* toast */

    #toast {

        position:fixed;
        right:24px;
        bottom:24px;
        z-index:999;
        display:flex;
        flex-direction:column;
        gap:10px;
        pointer-events:none;
        align-items:flex-end

    }

    .toast {

        background:var(--card);
        border:1px solid var(--gold-dim);
        color:var(--cream);
        padding:12px 16px;
        border-radius:8px;
        font-size:13px;
        box-shadow:0 10px 30px rgba(0,0,0,.5);
        animation:tin .3s ease;
        max-width:340px;
        line-height:1.4

    }

    .toast.err {

        border-color:var(--red)

    }

    .toast.warn {

        border-color:var(--amber);
        background:#241d0c

    }

    .toast.ok {

        border-color:var(--green)

    }

    .toast b {

        color:var(--gold);
        font-weight:600

    }

    @keyframes tin {

        from {

            opacity:0;
            transform:translateY(10px) scale(.97)

        }

        to {

            opacity:1;
            transform:none

        }

    }

    /* ══ RESPONSIVE ══ */

    @media(min-width:1600px) {

        .page-body {

            max-width:1560px

        }

    }

    @media(min-width:2100px) {

        .page-body {

            max-width:1840px

        }

    }

    @media(max-width:1024px) {

        #sidebar {

            transform:translateX(-102%);
            visibility:hidden;
            width:min(290px,86vw);
            z-index:200

        }

        body.nav-open #sidebar {

            transform:none;
            visibility:visible;
            box-shadow:0 0 60px rgba(0,0,0,.75);
            transition:transform .3s ease,visibility 0s

        }

        .nav-scrim {

            display:block;
            position:fixed;
            inset:0;
            background:rgba(0,0,0,.62);
            z-index:150;
            opacity:0;
            pointer-events:none;
            transition:opacity .3s

        }

        body.nav-open .nav-scrim {

            opacity:1;
            pointer-events:auto

        }

        body.nav-open {

            overflow:hidden

        }

        #mainContent {

            margin-left:0

        }

        .burger {

            display:inline-flex

        }

        .topbar {

            padding:0 20px

        }

        .page-body {

            padding:22px 20px 56px

        }

        .nav-item {

            padding:13px 12px

        }

    }

    @media(max-width:900px) {

        .grid-a,.grid-b {

            grid-template-columns:1fr

        }

    }

    @media(max-width:760px) {

        .topbar {

            height:58px;
            padding:0 12px 0 14px

        }

        .topbar-title {

            font-size:19px

        }

        .topbar-sub {

            font-size:9px;
            letter-spacing:.16em

        }

        .topbar-user,.hide-sm {

            display:none

        }

        .topbar-period {

            padding:5px 10px;
            font-size:10px

        }

        .page-body {

            padding:14px 12px 44px;
            gap:20px

        }

        .kpi-row,.kpi-row.k4,.kpi-row.k5 {

            grid-template-columns:repeat(2,1fr);
            gap:10px

        }

        .kpi {

            padding:13px 14px

        }

        .kpi-v {

            font-size:27px

        }

        .kpi-l {

            font-size:10px;
            letter-spacing:.09em

        }

        .panel {

            padding:16px 14px

        }

        .section-title {

            font-size:17px

        }

        .section-meta {

            display:none

        }

        .toolbar {

            gap:8px

        }

        .toolbar .fi,.toolbar select.fi {

            flex:1 1 calc(50% - 4px)

        }

        .search {

            flex:1 1 100%

        }

        .chips {

            flex:1 1 100%;
            overflow-x:auto;
            flex-wrap:nowrap;
            padding-bottom:2px;
            scrollbar-width:none

        }

        .chips::-webkit-scrollbar {

            display:none

        }

        .filter-bar {

            padding:12px

        }

        .fgrp {

            flex:1 1 calc(50% - 6px)

        }

        .fgrp select.fi,.fgrp input.fi {

            min-width:0;
            width:100%

        }

        .fspacer {

            display:none

        }

        .filter-bar .btn-ghost,.toolbar .btn-ghost {

            flex:1 1 100%;
            justify-content:center

        }

        .pager {

            justify-content:center

        }

        .pg-info {

            width:100%;
            text-align:center

        }

        /* tables → cards (gamitin ang data-l sa bawat td) */

        .table-card {

            background:none;
            border:none;
            overflow:visible

        }

        .table-card table,.table-card thead,.table-card tbody,.table-card tr,.table-card td {

            display:block;
            width:100%

        }

        .table-card thead {

            display:none

        }

        .table-card tbody tr {

            background:var(--card);
            border:1px solid var(--border);
            border-radius:10px;
            margin-bottom:10px;
            padding:12px 14px

        }

        .table-card tbody tr:hover {

            background:var(--card)

        }

        .table-card tbody td {

            display:flex;
            justify-content:space-between;
            align-items:center;
            gap:14px;
            padding:6px 0;
            border:none;
            text-align:right

        }

        .table-card tbody td::before {

            content:attr(data-l);
            font-size:10px;
            letter-spacing:.12em;
            text-transform:uppercase;
            color:var(--muted);
            text-align:left;
            flex-shrink:0

        }

        .table-card tbody td.pcell {

            display:block;
            text-align:left;
            padding-bottom:9px;
            margin-bottom:4px;
            border-bottom:1px dashed var(--border)

        }

        .table-card tbody td.pcell::before,.table-card tbody td.act::before {

            display:none

        }

        .table-card tbody td.act {

            padding-top:10px

        }

        .table-card tbody td.act .mini-btn {

            width:100%;
            padding:12px

        }

        .empty-row {

            padding:0!important;
            border:none!important;
            background:none!important

        }

        .empty-row td {

            justify-content:center

        }

        #toast {

            left:12px;
            right:12px;
            bottom:calc(12px + env(safe-area-inset-bottom));
            align-items:stretch

        }

        .toast {

            max-width:none

        }

    }

    @media(max-width:380px) {

        .kpi-v {

            font-size:24px

        }

        .topbar-sub {

            display:none

        }

    }

    @media(pointer:coarse) {

        .chip,.mini-btn {

            min-height:40px

        }

        .fi {

            font-size:16px;
            min-height:44px

        }

        .btn {

            min-height:44px

        }

    }

    @media(prefers-reduced-motion:reduce) {

        *,*::before,*::after {

            animation-duration:.01ms!important;
            animation-iteration-count:1!important;
            transition-duration:.01ms!important

        }

    }

    @media print {

        #sidebar,.topbar,.toolbar,.filter-bar,.pager,.no-print,#toast,.nav-scrim {

            display:none!important

        }

        #mainContent {

            margin:0

        }

        body {

            background:#fff;
            color:#111;
            display:block

        }

        body::before {

            display:none

        }

        .page-body {

            padding:0;
            max-width:none

        }

        .kpi,.panel,.table-card {

            background:#fff;
            border-color:#bbb;
            color:#111

        }

        .kpi-v,.section-title,.pname,tbody td {

            color:#111!important

        }

        thead th {

            background:#eee;
            color:#333

        }

    }
    
</style>
<?= $headExtra ?>
</head>
<body>

<div class="nav-scrim" id="navScrim"></div>
<aside id="sidebar" aria-label="Admin navigation">
    <div class="sb-brand">
        <div class="sb-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#e05a5a" stroke-width="1.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></div>
        <div><div class="sb-title">SIPPERÉ <span>Café</span></div><div class="sb-sub">Admin Panel</div></div>
    </div>
    <nav class="sb-nav">
    <?php include __DIR__ . '/admin-nav.php'; ?>

    <?php include __DIR__ . '/features-menu.php'; ?>

    <div class="sb-nav-label">Site</div>
    <a href="../order-type.php" class="nav-item" target="_blank">
        <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg></span>
        View Menu
    </a>
    </nav>
    <div class="sb-footer">
        <a href="admin-logout.php" class="nav-item logout">
            <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/></svg></span>
            Logout
        </a>
    </div>
</aside>

<div id="mainContent">
    <div class="topbar">
        <div class="topbar-left">
            <button type="button" class="burger" id="burger" aria-label="Open menu" aria-expanded="false" aria-controls="sidebar">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            </button>
            <div><div class="topbar-sub"><?= $eb ?></div><div class="topbar-title"><?= $t ?></div></div>
        </div>
        <div class="topbar-right">
            <div class="topbar-user">Logged in as <span><?= $user ?></span></div>
            <?= $topRight ?>
        </div>
    </div>

    <div class="page-body">
<?php
}

function adminPageEnd(): void
{
    ?>
    </div>
</div>

<div id="toast"></div>

<script>

/* Shared helpers: window.AD */
(function () {

    const $ = (s, r) => (r || document).querySelector(s);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ( { '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const num = v => Number(v).toLocaleString('en-PH');

    const peso = (v, d = 0) => '₱' + Number(v).toLocaleString('en-PH', {
        
        minimumFractionDigits: d, 
        maximumFractionDigits: d
    
    }

    );
    
    const cap = s => s ? s.charAt(0).toUpperCase() + s.slice(1) : '';

    function toast(html, cls) {

        const box = $('#toast'); 
        
            if (!box) 
                
                return;
        
        const t = document.createElement('div'); 
        
            t.className = 'toast ' + (cls || ''); 
            t.innerHTML = html;

        box.appendChild(t); 
        
            setTimeout(() => t.remove(), 4800);

        while (box.children.length > 4) 
            
            box.firstChild.remove();

    }

    /* Pager: el = container, attr = data-attribute na ilalagay sa mga button (hal. 'data-pg') */
    function buildPager(el, total, page, perPage, attr) {

        const pages = Math.max(1, Math.ceil(total / perPage));

        if (total <= perPage) { 
            
            el.innerHTML = ''; 
            
            return; 
        
        }

        const from = (page - 1) * perPage + 1, to = Math.min(total, page * perPage);

        let btns = '', last = 0;
        
        for (let i = 1; i <= pages; i++) {
            
            if (i !== 1 && i !== pages && Math.abs(i - page) > 1) 
                
                continue;

            if (i - last > 1) 
                
            btns += '<span class="pg-dots">…</span>';
            btns += `<button type="button" class="pg ${i === page ? 'on' : ''}" ${attr}="${i}">${i}</button>`;
            last = i;
        
        }

        el.innerHTML = `
        
            <span class="pg-info">Showing ${from}–${to} of ${total}</span>

            <div class="pg-btns">
                <button type="button" class="pg" ${attr}="${page - 1}" aria-label="Previous page" ${page === 1 ? 'disabled' : ''}>‹</button>
                ${btns}
                <button type="button" class="pg" ${attr}="${page + 1}" aria-label="Next page" ${page === pages ? 'disabled' : ''}>›</button>
            </div>`;

    }

    window.AD = {$, esc, num, peso, cap, toast, buildPager};

    /* sidebar dropdowns + drawer */
    document.querySelectorAll('.nav-toggle').forEach(btn => btn.addEventListener('click', () => {

        const open = btn.closest('.nav-group').classList.toggle('open'); 
        
            btn.setAttribute('aria-expanded', open);

    }

    )

    );

    const burger = $('#burger');
    
    function setNav(o) { 
        
        document.body.classList.toggle('nav-open', o); 
        
        burger.setAttribute('aria-expanded', o); 
    
    }

    burger.addEventListener('click', () => setNav(!document.body.classList.contains('nav-open')));

    $('#navScrim').addEventListener('click', () => setNav(false));

    document.addEventListener('keydown', e => { 
        
        if (e.key === 'Escape') 
            
            setNav(false); 
        
    }

    );

    window.matchMedia('(min-width:1025px)').addEventListener('change', e => { 
        
        if (e.matches) 
            
            setNav(false); 
        
    }

    );
    \
}

)

();
</script>
<?php
}

}