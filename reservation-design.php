/* Design lang para sa reservation-menu.php. Walang tinatamaang product card. */
@import url('https://fonts.googleapis.com/css2?family=Cinzel:wght@400;500;600;700&display=swap');

.top-strip,header,#sidebar,.branch-bar,.hero,.mode-note,.filter-bar,.pagination-wrap,footer{--muted:#8d8368;--border:#2e2616}

/* TOP STRIP + HEADER */
.top-strip{background:#050403;color:#c9a84c;font-family:'Cinzel',serif;border-bottom:1px solid #8a6f2e}
header{background:rgba(10,9,7,.96);border-bottom-color:#2e2616}
@media(min-width:641px){.header-inner{height:76px}}
.brand-name{font-family:'Cinzel',serif;letter-spacing:.06em}
.brand-name .bn-cafe{font-family:'Cormorant Garamond',serif}
#sidebarToggle{border-radius:50%;color:#c9a84c;background:rgba(201,168,76,.06)}
.header-home-link{text-transform:uppercase;letter-spacing:.14em;font-size:12px;border-color:transparent}
.header-cart-pill{color:#e6c777}
.header-cart-count{background:linear-gradient(180deg,#f0d78e,#b8903a)}

/* SIDEBAR */
#sidebar{background:linear-gradient(180deg,#17130c,#0c0a07);border-right-color:#8a6f2e}
.sb-brand-name,.sb-nav-label{font-family:'Cinzel',serif}
.sb-link{border-radius:100px}

/* BRANCH SWITCHER */
.branch-bar{width:max-content;max-width:calc(100% - 32px);margin:24px auto 0;padding:5px;gap:4px;border:1px solid #2e2616;border-radius:100px;background:#0b0905}
.branch-btn{border-color:transparent}
.branch-btn.active{background:linear-gradient(180deg,#e6c777,#b8903a);color:#1a1400;border-color:#f0d78e;font-weight:600}
.branch-btn.active .branch-dot{background:#1a1400}

/* HERO: temple frame */
.hero{max-width:1176px;width:calc(100% - 64px);margin:24px auto 30px;padding:52px 64px 40px;border-bottom:9px solid #8a6f2e;
  background:repeating-linear-gradient(90deg,#8a6f2e 0 7px,transparent 7px 14px) top/100% 9px no-repeat,radial-gradient(ellipse 65% 90% at 50% 0%,rgba(201,168,76,.14),transparent 70%),linear-gradient(180deg,#17130c,#0f0c07)}
.hero::before,.hero::after{content:'';position:absolute;top:9px;bottom:0;width:26px;border-top:10px solid #d9b95a;border-bottom:10px solid #8a6f2e;
  background:repeating-linear-gradient(90deg,rgba(0,0,0,.55) 0 2px,transparent 2px 6px),linear-gradient(90deg,#17120a,#d9b95a,#17120a)}
.hero::before{left:10px}
.hero::after{right:10px}
.hero h1{font-family:'Cinzel',serif;font-size:clamp(34px,5.2vw,60px);line-height:1.15}
.hero h1 em{font-family:'Cormorant Garamond',serif;color:#e6c777;font-size:1.18em}
.hero p{color:#a89d80}

/* PAALALA + FILTER */
.mode-note{max-width:1240px;margin:0 auto 30px}
.mode-note-inner{background:#12100b;border-color:#5d4a1d;color:#a89d80;padding:16px 22px}
.filter-bar{width:max-content;max-width:calc(100% - 32px);margin:0 auto 34px;padding:5px;gap:4px;flex-wrap:nowrap;justify-content:flex-start;overflow-x:auto;scrollbar-width:none;border:1px solid #2e2616;border-radius:100px;background:#12100b;scroll-margin-top:90px}
.filter-btn{flex:none;border-color:transparent}

/* SECTION TITLE */
.section-head::before{content:'';width:9px;height:9px;flex:none;background:#c9a84c;transform:rotate(45deg)}
.section-head h2{font-family:'Cinzel',serif;font-style:normal;letter-spacing:.08em;text-transform:uppercase}
@media(min-width:641px){.section-head h2{font-size:22px}}
.section-head .sh-line{background:linear-gradient(90deg,#8a6f2e,transparent)}
.section-head .sh-count{color:#c9a84c;padding:7px 14px;border:1px solid #8a6f2e;border-radius:100px}

/* PAGINATION + TOAST */
.page-btn{border-radius:100px}
.page-btn.active{background:linear-gradient(180deg,#e6c777,#b8903a);color:#1a1400}
#toast{background:#17130c;border-radius:100px}

/* FOOTER */
footer{background:#050403;border-top-color:#8a6f2e;padding:56px max(32px,calc((100% - 1176px)/2)) 30px;display:grid;grid-template-columns:1fr auto;column-gap:24px;align-items:center;text-align:left}
footer::before{top:14px;left:0;transform:none;width:100%;height:16px;opacity:.8;background:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='16' height='16'><path d='M0 13H16M13 13V3H3V10H10V6' fill='none' stroke='%23c9a84c' stroke-width='1.4'/></svg>") repeat-x center}
footer::after{content:'';position:absolute;top:0;left:0;right:0;height:8px;background:repeating-linear-gradient(90deg,#8a6f2e 0 7px,transparent 7px 14px)}
.f-brand{grid-column:1;font-family:'Cinzel',serif;font-size:20px;letter-spacing:.12em}
.f-tag{grid-column:1;margin:0}
footer p{grid-column:2;grid-row:1;text-align:right}
footer p:last-child{grid-row:2}

/* MOBILE */
@media(max-width:640px){
  .hero{width:calc(100% - 24px);padding:36px 30px 30px;margin-top:18px}
  .hero::before,.hero::after{width:12px}
  .hero::before{left:6px}
  .hero::after{right:6px}
  .hero p br{display:none}
  footer{grid-template-columns:1fr;text-align:center;row-gap:6px}
  .f-brand,.f-tag,footer p,footer p:last-child{grid-column:1;grid-row:auto;text-align:center}
}