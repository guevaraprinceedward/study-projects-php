<style>

  /* ═══ PREMIUM GLASS LAYER (i-include pagkatapos ng upgrade.php) ═══ */

  :root {

      --glass:linear-gradient(160deg,rgba(255,240,200,.10),rgba(255,240,200,.02) 45%,rgba(201,168,76,.07));
      --edge:linear-gradient(160deg,rgba(255,232,166,.85),rgba(201,168,76,.16) 35%,rgba(201,168,76,.10) 68%,rgba(230,199,119,.6))

  }

  /* ── GLASS BUTTONS ── */

  .btn-primary,.btn-ghost,.nav-cta,.sig-add,.cf-nav .arr {

      border-radius:999px;
      border:1px solid rgba(240,215,142,.45);
      backdrop-filter:blur(14px) saturate(160%);
      -webkit-backdrop-filter:blur(14px) saturate(160%);
      box-shadow:inset 0 1px 0 rgba(255,248,220,.35),inset 0 -10px 20px -12px rgba(230,199,119,.45),0 14px 30px -16px rgba(0,0,0,.9);
      transition:background .3s,border-color .3s,box-shadow .3s,transform .25s,filter .3s

  }

  .btn-primary,.sig-add,nav a.nav-cta {

      background:linear-gradient(180deg,rgba(245,220,146,.34),rgba(201,168,76,.14) 50%,rgba(201,168,76,.26)) !important;
      color:#fff3cf !important;
      text-shadow:0 1px 8px rgba(0,0,0,.5)

  }

  .btn-ghost,.cf-nav .arr {

      background:var(--glass);
      color:var(--gold-bright)

  }

  .btn-primary:hover,.btn-ghost:hover,nav a.nav-cta:hover,.sig-add:hover:not(:disabled),.cf-nav .arr:hover {

      border-color:#f8e4a6;
      filter:brightness(1.15);
      box-shadow:inset 0 1px 0 rgba(255,248,220,.6),inset 0 -12px 24px -10px rgba(230,199,119,.7),0 0 34px -8px rgba(230,199,119,.6)

  }

  .sig-add.added {

      background:rgba(240,234,216,.92) !important;
      color:#1a1400 !important;
      text-shadow:none

  }

  .sig-add:disabled:not(.added) {

      opacity:.55

  }

  .nav-toggle {

      background:var(--glass);
      backdrop-filter:blur(12px);
      -webkit-backdrop-filter:blur(12px)

  }

  /* ── OVERALL ELEGANCE ── */

  header.scrolled {

      background:rgba(10,9,7,.72);
      box-shadow:0 18px 40px -28px #000

  }

  .hero-stats {

      border:1px solid rgba(230,199,119,.22);
      border-radius:22px;
      background:var(--glass);
      box-shadow:inset 0 1px 0 rgba(255,248,220,.14),0 30px 50px -34px #000

  }

  .hero-stats>div:first-child {

      padding-left:22px

  }

  .sig-card,.branch-card,.testi-card {

      border-radius:22px;
      border-color:rgba(230,199,119,.28)

  }

  .sig-card {

      background:linear-gradient(170deg,rgba(45,36,20,.97),rgba(15,12,7,.98))

  }

  .branch-card,.testi-card {

      background:var(--glass),rgba(17,14,8,.88)

  }

  .branch-media {

      border-radius:14px

  }

  /* ── LIQUID GLASS BUTTONS ── */

  .btn-primary,.btn-ghost,nav a.nav-cta,.sig-add {

      position:relative;
      isolation:isolate;
      overflow:hidden

  }

  .btn-primary,.btn-ghost {

      padding:18px 34px

  }

  .btn-primary::before,.btn-ghost::before,nav a.nav-cta::before,.sig-add::before {

      content:'';
      position:absolute;
      left:8%;
      right:8%;
      top:2px;
      height:44%;
      border-radius:999px;
      pointer-events:none;
      z-index:-1;
      background:linear-gradient(180deg,rgba(255,255,255,.34),rgba(255,255,255,0))

  }

  /* ── YOUR PERFECT CUP: cinematic photo + glass ── */

  .cta-wrap .cn-pediment,.cta-wrap .cn-entab,.cta-wrap .pilaster,.cta-wrap .steps,.cta-steam {

      display:none

  }

  .cta-wrap .colonnade {

      border-radius:36px;
      overflow:hidden;
      padding:56px;
      border:1px solid rgba(245,220,146,.34);
      background:linear-gradient(90deg,rgba(10,7,4,.15),rgba(10,7,4,.55)),url("https://images.unsplash.com/photo-1445116572660-236099ec97a0?q=80&w=1800&auto=format&fit=crop") center/cover,#1b0910;
      box-shadow:0 50px 90px -50px #000

  }

  .cta-wrap .cn-body {

      padding:0;
      justify-content:flex-end

  }

  .cta-wrap .cta-band {

      flex:0 1 540px;
      padding:56px 44px;
      text-align:left;
      border-radius:28px;
      border:1px solid rgba(255,244,210,.3);
      background:linear-gradient(150deg,rgba(255,248,225,.18),rgba(20,12,8,.5) 55%);
      backdrop-filter:blur(26px) saturate(170%);
      -webkit-backdrop-filter:blur(26px) saturate(170%);
      box-shadow:inset 0 1px 0 rgba(255,255,255,.34),0 30px 60px -30px #000

  }

  .cta-wrap .cta-band h2 {

      font-size:clamp(28px,4vw,44px);
      line-height:1.25

  }

  .cta-wrap .cta-band p {

      margin-inline:0;
      color:#f4eedc

  }

  @media(max-width:640px) {

      .cta-wrap .colonnade {

          padding:180px 12px 12px

      }

      .cta-wrap .cta-band {

          padding:36px 22px

      }

  }

  </style>
  <?php $bd = $branch ?? 'laguna';
  $ico = function($d){ return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6">'.$d.'</svg>'; };
  $pin = $ico('<path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0z"/><circle cx="12" cy="10" r="3"/>'); ?>
  <style>

  .bd {

      display:grid;
      grid-template-columns:300px 520px 300px;
      grid-auto-rows:580px;
      gap:16px;
      justify-content:center

  }

  .bd-card {

      position:relative;
      display:flex;
      align-items:flex-end;
      padding:16px;
      border-radius:28px;
      overflow:hidden;
      border:1px solid rgba(230,199,119,.4);
      background:var(--photo);
      background-size:cover;
      background-position:center;
      box-shadow:0 40px 70px -40px #000;
      transition:box-shadow .4s,border-color .4s

  }

  .bd-card.on {

      border-color:#e6c777;
      box-shadow:0 0 44px -16px rgba(230,199,119,.7)

  }

  .bd-card.on::before {

      content:'';
      position:absolute;
      inset:9px;
      border:1px solid rgba(230,199,119,.4);
      border-radius:20px;
      pointer-events:none

  }

  .bd-tag {

      position:absolute;
      top:16px;
      left:16px;
      padding:6px 14px;
      border-radius:99px;
      font-size:12px;
      letter-spacing:.08em;
      text-transform:uppercase;
      color:var(--gold-bright);
      background:rgba(20,14,8,.7);
      border:1px solid rgba(230,199,119,.25)

  }

  .bd-glass {

      position:relative;
      width:100%;
      padding:20px;
      border-radius:20px;
      border:1px solid rgba(255,244,210,.22);
      background:linear-gradient(150deg,rgba(120,100,76,.42),rgba(24,16,10,.66));
      backdrop-filter:blur(18px) saturate(150%);
      -webkit-backdrop-filter:blur(18px) saturate(150%);
      box-shadow:inset 0 1px 0 rgba(255,255,255,.22)

  }

  .bd svg {

      width:20px;
      height:20px;
      flex:none

  }

  .bd-ic {

      display:grid;
      place-items:center;
      width:44px;
      height:44px;
      margin-bottom:18px;
      border-radius:50%;
      color:var(--gold-bright);
      background:rgba(255,240,200,.1);
      border:1px solid rgba(230,199,119,.35)

  }

  .bd h3 {

      display:flex;
      align-items:center;
      gap:10px;
      font:600 21px var(--serif);
      text-transform:uppercase;
      color:var(--cream);
      margin-bottom:10px

  }

  .bd p {

      font-size:14px;
      line-height:1.7;
      color:#f4eedc;
      margin-bottom:14px

  }

  .bd-btn {

      display:inline-block;
      padding:9px 18px;
      border-radius:99px;
      font-size:13px;
      font-weight:600;
      text-decoration:none;
      color:#241a04;
      background:linear-gradient(180deg,#f8e4a6,#c9a04a);
      box-shadow:inset 0 1px 0 #fff8;
      transition:filter .3s

  }

  .bd-btn:hover {

      filter:brightness(1.12)

  }

  .bd-chip {

      display:inline-block;
      margin-top:10px;
      padding:6px 12px;
      border-radius:99px;
      font-size:12px;
      color:#d9ceb2;
      background:rgba(255,248,225,.09);
      border:1px solid rgba(255,244,210,.14)

  }

  .bd-two {

      display:grid;
      grid-template-columns:1fr 1fr;
      gap:10px;
      margin-bottom:14px

  }

  .bd-two a {

      padding:10px 12px;
      border-radius:12px;
      text-decoration:none;
      font:600 14px var(--serif);
      text-transform:uppercase;
      color:var(--cream);
      background:rgba(255,248,225,.08);
      border:1px solid rgba(255,244,210,.14)

  }

  .bd-two a.sel {

      border-color:#e6c777;
      background:rgba(230,199,119,.16)

  }

  .bd-two small {

      display:block;
      margin-top:4px;
      font:11px 'Jost',sans-serif;
      text-transform:none;
      color:#cfc3a5

  }

  .bd-row {

      display:flex;
      gap:16px;
      align-items:flex-end;
      justify-content:space-between

  }

  .bd-row .bd-chip {

      margin-left:8px

  }

  .bd-map {

      display:grid;
      place-items:center;
      flex:none;
      width:84px;
      height:84px;
      border-radius:14px;
      border:1px solid #e6c777;
      color:var(--gold-bright);
      background:repeating-linear-gradient(35deg,transparent 0 17px,#ffffff1f 17px 19px),repeating-linear-gradient(115deg,transparent 0 23px,#ffffff1f 23px 25px),#24201a

  }

  .bd-nav {

      display:flex;
      justify-content:center;
      align-items:center;
      gap:14px;
      margin-top:40px;
      flex-wrap:wrap

  }

  .bd-nav button {

      background:none;
      border:0;
      cursor:pointer;
      font:15px 'Jost',sans-serif;
      color:var(--muted)

  }

  .bd-nav button.on {

      color:var(--gold-bright);
      font-weight:600

  }

  .bd-nav i {

      width:60px;
      height:1px;
      background:var(--gold-dim)

  }

  .bd-nav .bd-chip {

      margin:0 0 0 8px;
      text-decoration:none;
      text-transform:uppercase

  }

  @media(max-width:1215px) {

      .bd {

          display:flex;
          flex-wrap:wrap

      }

      .bd-card {

          width:340px;
          max-width:100%;
          height:560px

      }

      .bd-mid {

          width:696px

      }

  }

  @media(max-width:480px) {

      .bd-mid {

          height:620px

      }

      .bd-two {

          grid-template-columns:1fr

      }

      .bd-map {

          display:none

      }

      .bd-row .bd-chip {

          margin-left:0

      }

  }

</style>

<template id="bdTpl">
<div>
  <div class="bd">
    <article class="bd-card" style="--photo:url('images/pourover.jpg'),url('https://images.unsplash.com/photo-1509042239860-f550ce710b93?q=80&w=900&auto=format&fit=crop')">
      <span class="bd-tag">01 / Crafted Fresh</span>
      <div class="bd-glass">
        <span class="bd-ic"><?= $ico('<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M10 14h4"/>') ?></span>
        <h3>Made to Order</h3>
        <p>Every drink is pulled fresh the moment you order — nothing sits waiting on a shelf.</p>
        <a class="bd-btn" href="menu.php">Explore Menu →</a><br>
        <span class="bd-chip">Single Origin · Fresh Roast</span>
      </div>
    </article>
    <article class="bd-card bd-mid on" style="--photo:url('images/cafe.jpg'),url('https://images.unsplash.com/photo-1554118811-1e0d58224f24?q=80&w=1200&auto=format&fit=crop')">
      <div class="bd-glass">
        <h3><?= $pin ?> Two Locations</h3>
        <div class="bd-two">
          <a href="?branch=laguna#branches" class="<?= $bd === 'laguna' ? 'sel' : '' ?>">Laguna Branch<small>Nuvali Estate · Open 7AM – 10PM</small></a>
          <a href="?branch=manila#branches" class="<?= $bd === 'manila' ? 'sel' : '' ?>">Manila Branch<small>BGC, Taguig · Open 8AM – 11PM</small></a>
        </div>
        <div class="bd-row">
          <div>
            <p>Laguna and Manila branches, each with a bespoke menu tuned to its own neighborhood.</p>
            <a class="bd-btn" href="#branches">Explore Locations →</a><span class="bd-chip">Dine-in · Takeaway · Al Fresco</span>
          </div>
          <a class="bd-map" href="#branches" aria-label="See our branches"><?= $pin ?></a>
        </div>
      </div>
    </article>
    <article class="bd-card" style="--photo:url('images/beans.jpg'),url('https://images.unsplash.com/photo-1447933601403-0c6688de566e?q=80&w=900&auto=format&fit=crop')">
      <span class="bd-tag">02 / Our Standard</span>
      <div class="bd-glass">
        <span class="bd-ic"><?= $ico('<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>') ?></span>
        <h3>Consistent Quality</h3>
        <p>The same recipe, the same standard, every single visit — no surprises, just good coffee.</p>
        <a class="bd-btn" href="includes/about-us.php">Our Roasting Process →</a><br>
        <span class="bd-chip">100% Arabica</span>
      </div>
    </article>
  </div>
  <div class="bd-nav">
    <button type="button">01</button><i></i><button type="button" class="on">02</button><i></i><button type="button">03</button>
    <a class="bd-chip" href="includes/about-us.php">View All Story</a>
  </div>
</div>
</template>
<script>

  (function(){
      
      var grid=document.querySelector('.props-grid');

      if(!grid) 
        
          return;
      
          var box=document.getElementById('bdTpl').content.firstElementChild;
      
          grid.closest('.colonnade').replaceWith(box);
      
          var cards=box.querySelectorAll('.bd-card'), dots=box.querySelectorAll('.bd-nav button');
      
          function pick(i) {
            
              cards.forEach(function(c,n){c.classList.toggle('on',n===i);});
              dots.forEach(function(d,n){d.classList.toggle('on',n===i);});
      
          }
          
          cards.forEach(function(c,i) {
            
              c.addEventListener('mouseenter',function() {
                
                  pick(i);
                
              }
            
              );
            
          }
        
          );

          dots.forEach(function(d,i) {
            
              d.addEventListener('click',function() {
                
                  pick(i);

              if(innerWidth<1216) 
                
                  cards[i].scrollIntoView({behavior:'smooth',block:'center'});

              }
        
              );
            
          }
        
          );

  }
  
  )
  
  ();
  
</script>
<!-- ═══ PERFORMANCE LAYER: dapat ito ang huli para ma-override ang mga naunang style ═══ -->
<style>

    /* 1. Full-screen effects na nagpapabigat sa bawat frame */

    .grain {

        display:none

    }

    body::before {

        background:radial-gradient(ellipse 70% 50% at 8% 0%,rgba(201,168,76,.08),transparent 55%),radial-gradient(ellipse 55% 70% at 92% 100%,rgba(90,21,34,.14),transparent 55%)

    }

    /* 2. Walang live blur; mas solid na background ang kapalit */

    header,nav,.nav-toggle,.btn-primary,.btn-ghost,.nav-cta,nav a.nav-cta,.sig-add,.cf-nav .arr,.sig-rank, .hx-stats>div,.art-tag,.pc-panel,.pc-float,.pc-btn,.bd-glass {

        backdrop-filter:none!important;
        -webkit-backdrop-filter:none!important

    }

    header,header.scrolled {

        background:rgba(10,9,7,.95)

    }

    .hx-stats>div {

        background:rgba(28,23,14,.92)

    }

    .art-tag {

        background:rgba(18,15,9,.94)

    }

    .pc-panel,.pc-float {

        background:rgba(28,18,11,.88)

    }

    .bd-glass {

        background:linear-gradient(150deg,rgba(70,58,42,.9),rgba(24,16,10,.92))

    }

    /* 3. Scroll bar sa taas: transform imbes na width */

    .scroll-progress {

        width:100%;
        transform:scaleX(0);
        transform-origin:left

    }

    /* 4. Malambot na glow at usok na walang blur filter */

    .art-halo {

        filter:none;
        animation:none;
        background:radial-gradient(closest-side,#c9a84c,transparent);
        left:6%;
        right:6%;
        top:8%;
        bottom:18%;
        opacity:.18

    }

    .art-steam path,.pc-steam path {

        display:none

    }

    .art-steam,.pc-steam {

        background:radial-gradient(ellipse 22% 48% at 38% 55%,rgba(246,239,221,.28),transparent 100%),radial-gradient(ellipse 20% 42% at 62% 45%,rgba(246,239,221,.22),transparent 100%);
        opacity:0;
        animation:steamSoft 4.8s ease-in-out infinite

    }

    @keyframes steamSoft {

        0% {

            opacity:0;
            transform:translateY(18px)

        }

        40% {

            opacity:1

        }

        100% {

            opacity:0;
            transform:translateY(-28px)

        }

    }

    .steam,.cb.far,.pc-btn::after {

        filter:none

    }

    /* 5. box-shadow animation -> opacity */

    .hx-pill i {

        animation:pcBlink 2s ease-in-out infinite

    }

    /* 6. Pahinga ang animation ng section na wala sa screen */

    .offscreen,.offscreen *,.offscreen *::before,.offscreen *::after {

        animation-play-state:paused!important

    }

    @media(prefers-reduced-motion:reduce) {

        .art-steam,.pc-steam {

            display:none

        }

    }
    
</style>
<script>

    (function() {

        if(!('IntersectionObserver' in window)) 
            
            return;
        
        var io=new IntersectionObserver(function(list) {

            list.forEach(function(e) { 
                
                e.target.classList.toggle('offscreen',!e.isIntersecting); 
            
            }
        
            );

        }, {
            
            rootMargin:'100px'
        
        }
    
        );

        document.querySelectorAll('.hero,.band-dark,.pc').forEach(function(el) { 
            
            io.observe(el); 
        
        }
    
        );

    }

    )
    
    ();

</script>