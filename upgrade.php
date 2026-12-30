<?php

  /* Best sellers 4 to 9 for the current branch */
  $more = false;
  
  try {
  
  $more = isset($conn, $branchEsc) ? $conn->query(
      
      "SELECT p.*, COALESCE(SUM(oi.quantity),0) AS units_sold
      FROM products p
      LEFT JOIN order_items oi ON oi.product_id = p.id
      LEFT JOIN orders o ON o.id = oi.order_id AND o.status != 'cancelled'
      WHERE p.branch = '$branchEsc'
      GROUP BY p.id
      ORDER BY units_sold DESC, p.id DESC
      LIMIT 3, 6") : false;
  
  } catch (Throwable $e) { 
    
    error_log($e->getMessage()); 
    
  }

  $rank = 4;

?>

<template id="moreSig">
<?php while ($more && ($p = $more->fetch_assoc())): ?>

<article class="sig-card">

    <div class="sig-media">
        <span class="sig-keystone"></span>
        <span class="sig-rank">No. <?= $rank++ ?> Best Seller</span>
        <span class="sig-cat"><?= htmlspecialchars(ucfirst($p['category'] ?? 'coffee')) ?></span>
        <?php if (!empty($p['image'])): ?>
        <img src="<?= htmlspecialchars($p['image']) ?>" alt="<?= htmlspecialchars($p['name']) ?>" onerror="this.style.display='none'" decoding="async">
        <?php endif; ?>
    </div>

    <div class="sig-body">
        <h3 class="sig-name"><?= htmlspecialchars($p['name']) ?></h3>
        <p class="sig-desc"><?= htmlspecialchars(!empty($p['description']) ? $p['description'] : 'A signature preparation, crafted fresh to order every time.') ?></p>
        <div class="sig-foot">
            <div class="sig-price"><small>₱</small><?= number_format((float)$p['price'], 2) ?></div>
            <button class="sig-add" onclick="addSignature(<?= (int)$p['id'] ?>, this)">Add to Order</button>
        </div>
    </div>

</article>

<?php endwhile; ?>

</template>

<script>

(function(){
    
    var grid = document.querySelector('.sig-grid');
    
    if (!grid || !grid.querySelector('.sig-card')) 
      
      return;
    
    /* idagdag lang ang wala pa sa page, para walang dobleng product */
    var idOf = function(c) { 
      
      var b = c.querySelector('.sig-add'), m = b && (b.getAttribute('onclick') || '').match(/\d+/); return m ? m[0] : null; 
    
    };

    var have = Array.from(grid.querySelectorAll('.sig-card')).map(idOf);
    
    Array.from(document.getElementById('moreSig').content.querySelectorAll('.sig-card')).forEach(function(c) {

        if (have.indexOf(idOf(c)) === -1) 
          
          grid.appendChild(c);
    
    }
  
    );

    var sec = grid.closest('section'), note = sec && sec.querySelector('.section-hd p');
    
    if (note) 
      
      note.textContent = note.textContent.replace('The three most-ordered', 'The most-ordered');

}

)

();
</script>

<style>

  /* ── COVERFLOW ── */

  .cf.cf {

      display:block;
      position:relative;
      max-width:none;
      overflow:hidden;
      touch-action:pan-y

  }

  .cf>.cfc {

      position:absolute!important;
      top:20px;
      left:50%;
      width:min(373px,82vw);
      margin:0;
      cursor:pointer;
      transform:translateX(calc(-50% + var(--x))) scale(var(--s))!important;
      opacity:var(--o)!important;
      z-index:var(--z);
      transition:transform .5s var(--ease),opacity .5s,visibility 0s linear var(--vd,0s)!important;
      will-change:transform;
      transform-style:flat;
      transition-delay:0s!important

  }

  /* Pampadilim ng gilid na cards: opacity lang (mas magaan kaysa filter) */
  .cf>.cfc::after {
      content:'';
      position:absolute;
      inset:0;
      border-radius:inherit;
      background:#000;
      opacity:var(--dim,0);
      transition:opacity .5s;
      pointer-events:none;
      z-index:10
  }

  .cf>.cfc .sig-body { transform:none }

  .testi-card.cfc {

      height:310px;
      display:flex;
      flex-direction:column

  }

  .cfc .testi-msg {

      display:-webkit-box;
      -webkit-line-clamp:5;
      -webkit-box-orient:vertical;
      overflow:hidden;
      min-height:0

  }

  .cfc .testi-who {

      margin-top:auto

  }

  .cf-nav {

      display:flex;
      justify-content:center;
      align-items:center;
      gap:14px;
      margin-top:8px

  }

  .cf-nav .arr {

      width:42px;
      height:42px;
      border-radius:50%;
      border:0;
      background:var(--cream);
      color:#1a1400;
      font-size:22px;
      cursor:pointer

  }

  .cf-nav .pt {

      width:8px;
      height:8px;
      padding:0;
      border:0;
      border-radius:50%;
      background:var(--cream);
      opacity:.45;
      cursor:pointer;
      transition:.3s

  }

  .cf-nav .pt.on {

      background:var(--gold);
      opacity:1;
      transform:scale(1.4)

  }

  [data-crs].cf-on .crs-nav {

      display:none!important

  }

  .sig-card.cfc,.testi-card.cfc {

      background:#17130c!important

  }

  .testi-card.sample {

      border-style:dashed

  }

  .testi-tag {

      position:absolute;
      top:12px;
      left:50%;
      translate:-50% 0;
      font-size:9px;
      letter-spacing:.2em;
      text-transform:uppercase;
      color:#1a1405;
      background:#c9a84c;
      border-radius:20px;
      padding:3px 10px

  }

  /* ── SECTION HEADINGS: eyebrow always on its own line ── */

  .section-hd .section-eyebrow {

      display:flex

  }

  /* ── SIGNATURE: one fixed card size ── */

  .sig-card.cfc {

      width:min(372px,82vw);
      height:570px;
      display:flex;
      flex-direction:column

  }

  .sig-card.cfc .sig-media {

      height:337px;
      aspect-ratio:auto;
      flex:none

  }

  .sig-card.cfc .sig-body {

      flex:1;
      display:flex;
      flex-direction:column;
      padding:20px 12px 24px

  }

  .sig-card.cfc .sig-name {

      white-space:nowrap;
      overflow:hidden;
      text-overflow:ellipsis

  }

  .sig-card.cfc .sig-desc {

      display:-webkit-box;
      -webkit-line-clamp:2;
      -webkit-box-orient:vertical;
      overflow:hidden;
      height:3.4em;
      min-height:0

  }

  .sig-card.cfc .sig-foot {

      margin-top:auto

  }

  /* ── DETAILS: premium glass ── */

  .colonnade:has(.props-grid)>:not(.cn-body),.cn-body:has(.props-grid)>.pilaster {

      display:none

  }

  .cn-body:has(.props-grid) {

      padding:14px 0

  }

  .cn-body:has(.props-grid)::before {

      content:'';
      position:absolute;
      inset:-120px -60px;
      pointer-events:none;
      background:radial-gradient(closest-side,rgba(201,168,76,.13),transparent)

  }

  .props-grid {

      gap:28px;
      background:none;
      border:0;
      position:relative

  }

  .props-grid .prop-card,.props-grid .prop-card:last-child {

      border:1px solid transparent;
      border-radius:200px 200px 18px 18px;
      padding:54px 34px 48px;
      overflow:hidden;
      translate:0 0;
      background:radial-gradient(260px circle at var(--mx,50%) var(--my,0%),rgba(255,222,140,.13),transparent 70%) padding-box, linear-gradient(170deg,rgba(48,39,22,.85),rgba(14,11,7,.92)) padding-box, linear-gradient(165deg,#f5dc92,rgba(201,168,76,.18) 35%,rgba(201,168,76,.12) 70%,#a8852f) border-box;
      backdrop-filter:blur(20px);
      -webkit-backdrop-filter:blur(20px);
      box-shadow:0 40px 70px -40px #000;
      transition:translate .6s var(--ease),box-shadow .6s,opacity .7s,transform .7s

  }

  .prop-card::before {

      content:'';
      position:absolute;
      inset:9px;
      border:1px solid rgba(230,199,119,.22);
      border-radius:200px 200px 11px 11px;
      pointer-events:none

  }

  .prop-card::after {

      content:'';
      position:absolute;
      top:0;
      bottom:0;
      left:-70%;
      width:45%;
      background:linear-gradient(100deg,transparent,rgba(255,240,200,.09),transparent);
      transform:skewX(-18deg);
      transition:left .9s var(--ease);
      pointer-events:none

  }

  .prop-card:hover::after {

      left:130%

  }

  .props-grid .prop-card:hover {

      translate:0 -12px;
      box-shadow:0 50px 80px -40px #000,0 0 50px -12px rgba(201,168,76,.4)

  }

  .prop-num {

      display:none

  }

  .props-grid .prop-icon {

      position:relative;
      width:92px;
      height:92px;
      margin:0 auto 30px;
      border:0;
      color:#2a1f06;
      background:linear-gradient(145deg,#f8e4a6,#c9a84c 55%,#7d611f);
      box-shadow:inset 0 2px 3px rgba(255,255,255,.6),0 14px 30px -10px rgba(201,168,76,.6);
      transform:none

  }

  .prop-icon::after {

      content:'';
      position:absolute;
      inset:-9px;
      border-radius:50%;
      border:1px dashed rgba(230,199,119,.55);
      transition:rotate 1.2s var(--ease)

  }

  .prop-card:hover .prop-icon::after {

      rotate:90deg

  }

  .prop-icon svg {

      width:34px;
      height:34px;
      stroke-width:1.3

  }

  .props-grid h4 {

      font-size:19px;
      margin-bottom:0

  }

  .props-grid h4::after {

      content:'◆';
      display:block;
      width:54px;
      margin:16px auto;
      font-size:8px;
      line-height:1;
      color:var(--gold-bright);
      background:linear-gradient(var(--gold-dim),var(--gold-dim)) left/18px 1px no-repeat,linear-gradient(var(--gold-dim),var(--gold-dim)) right/18px 1px no-repeat;
      transition:width .5s var(--ease)

  }

  .prop-card:hover h4::after {

      width:100px

  }

  .props-grid p {

      font-size:14.5px;
      color:rgba(240,234,216,.76)

  }

  /* ── PILLARS: fluted Ionic columns ── */

  .story-fig .pilaster {

      width:58px;
      border:0;
      margin:0 14px;
      background:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='58' height='10' preserveAspectRatio='none'%3E%3Cdefs%3E%3ClinearGradient id='g'%3E%3Cstop stop-color='%23241b0a'/%3E%3Cstop offset='.4' stop-color='%23f3da94'/%3E%3Cstop offset='1' stop-color='%23302408'/%3E%3C/linearGradient%3E%3C/defs%3E%3Cpath fill='url(%23g)' d='M8 0h42v10H8z'/%3E%3Cpath stroke='%23000' stroke-opacity='.45' stroke-width='3' d='M14 0v10M22 0v10M30 0v10M38 0v10M45 0v10'/%3E%3C/svg%3E") center/58px 10px repeat-y

  }

  .story-fig .pilaster::before,.story-fig .pilaster::after {

      left:-8px;
      right:-8px;
      height:38px;
      border-radius:0;
      box-shadow:none;
      background:center/100% 100% no-repeat

  }

  .story-fig .pilaster::before {

      top:-18px;
      background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 74 38' preserveAspectRatio='none'%3E%3Cpath fill='%23d9b95a' d='M2 0h70v8H2zM10 8h54v16H10zM16 26h42v5H16zM18 33h38v5H18z'/%3E%3Cg fill='%23d9b95a' stroke='%233a2c0e' stroke-width='2'%3E%3Ccircle cx='12' cy='18' r='10'/%3E%3Ccircle cx='62' cy='18' r='10'/%3E%3Ccircle cx='12' cy='18' r='4'/%3E%3Ccircle cx='62' cy='18' r='4'/%3E%3C/g%3E%3C/svg%3E")

  }

  .story-fig .pilaster::after {

      bottom:-18px;
      background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 74 38' preserveAspectRatio='none'%3E%3Cg fill='%23b8943f' stroke='%23f0d78e'%3E%3Crect x='14' y='1' width='46' height='7' rx='3'/%3E%3Crect x='10' y='11' width='54' height='11' rx='5'/%3E%3Cpath d='M6 24h62v5H6zM1 30h72v7H1z'/%3E%3C/g%3E%3C/svg%3E")

  }

  .story-media {

      box-shadow:0 0 0 8px #0d0508,0 0 0 9px var(--gold),0 0 90px -10px rgba(201,168,76,.35)

  }

</style>

<script>

(function(){

  var still = matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* Realistic cup: same temple, same position */
  var cup = document.getElementById('cupArt');

  if (cup) {

    var leaf = '';
    
    for (var i = 0; i < 6; i++) {
      
      var y = 16 - i*7, w = 30 - i*4;
      
      leaf += '<path d="M'+(-w)+' '+(y-9)+'Q'+(-w*.6)+' '+(y+7)+' 0 '+y+'Q'+(w*.6)+' '+(y+7)+' '+w+' '+(y-9)+'Q0 '+(y+3)+' '+(-w)+' '+(y-9)+'Z"/>';
    
    }
    
    var g = function(id, stops, attr, type){
      
      return '<'+(type||'linearGradient')+' id="'+id+'" '+(attr||'')+'>'+stops.map(function(s){ return '<stop offset="'+s[0]+'" stop-color="'+s[1]+'"/>'; }).join('')+'</'+(type||'linearGradient')+'>';
    
    };
    
    cup.innerHTML = '<defs>'+
      g('cB',[[0,'#8f8573'],[.2,'#f4eee0'],[.36,'#fffdf7'],[.68,'#d8cebb'],[1,'#6f6655']])+
      g('cS',[[0,'#fdf9ef'],[.6,'#cfc5b0'],[1,'#776d5b']],'x1="0" y1="0" x2=".3" y2="1"')+
      g('cC',[[0,'#d9a25f'],[.55,'#a9652c'],[.85,'#6e3a16'],[1,'#3d1d09']],'cx="45%" cy="42%"','radialGradient')+
      '</defs>'+
      '<ellipse cx="124" cy="194" rx="112" ry="17" fill="#000" opacity=".55" filter="url(#rbBlur)"/>'+
      '<ellipse cx="120" cy="180" rx="110" ry="24" fill="#8d836f"/><ellipse cx="120" cy="175" rx="110" ry="23" fill="url(#cS)" stroke="#c9a84c" stroke-width="1.6"/>'+
      '<ellipse cx="120" cy="175" rx="76" ry="14" fill="#c4baa5"/><ellipse cx="120" cy="176" rx="70" ry="12" fill="#ded5c2"/>'+
      '<ellipse cx="128" cy="174" rx="52" ry="9" fill="#2a2116" opacity=".45" filter="url(#rbBlurS)"/>'+
      '<path d="M178 76C228 68 222 138 162 136" fill="none" stroke="#a89e8a" stroke-width="15" stroke-linecap="round"/><path d="M178 73C222 68 218 130 164 132" fill="none" stroke="#f7f2e6" stroke-width="6" stroke-linecap="round"/>'+
      '<path d="M54 58C54 118 72 160 92 171Q120 180 148 171C168 160 186 118 186 58Z" fill="url(#cB)"/>'+
      '<path d="M70 80C73 115 82 142 96 160" fill="none" stroke="#fff" stroke-width="7" stroke-linecap="round" opacity=".75" filter="url(#rbBlurS)"/>'+
      '<ellipse cx="120" cy="58" rx="66" ry="19" fill="#fbf7ec"/><ellipse cx="120" cy="59" rx="60" ry="15.5" fill="#8a7a62"/>'+
      '<ellipse cx="120" cy="61" rx="58" ry="14" fill="url(#cC)"/>'+
      '<g transform="translate(120 62) scale(1 .3)" fill="#f8ead0" opacity=".95">'+leaf+'<path d="M0-36c9-12 23 3 0 18-23-15-9-30 0-18z"/><path d="M-2-24h4l-1 62h-2z"/></g>'+
      '<ellipse cx="120" cy="58" rx="66" ry="19" fill="none" stroke="#d8b65c" stroke-width="2"/>'+
      '<g stroke="#c9a84c" stroke-linecap="round" fill="#e6c777"><path d="M40 184L86 190" stroke-width="4"/><ellipse cx="93" cy="191" rx="12" ry="5"/></g>'+
      '<use href="#rbBean" x="196" y="166" width="14" height="19" transform="rotate(38 203 175)"/><use href="#rbBean" x="180" y="181" width="12" height="16" transform="rotate(-50 186 189)"/>';
  
  }

  /* I-off ang lumang sideways carousel para iisa lang ang pang-scroll */
  function takeOver(track){

    var wrap = track.closest('[data-crs]');
    
    if (!wrap) 
      
      return;
    
    wrap.classList.add('cf-on');
    
    track.classList.remove('crs-track', 'testi-track');
    track.scrollTo = function(){};
    track.scrollLeft = 0;
  
  }

  /* Coverflow carousel */
  function coverflow(box, cards, ms){
    
    var n = cards.length, cur = 0, paused = false, sx = null;
    
    box.classList.add('cf');
    box.removeAttribute('data-reveal');
    
    var nav = document.createElement('div');
    
    nav.className = 'cf-nav';
    
    function btn(cls, label, text, fn){
      
      var b = document.createElement('button');
      
      b.type = 'button'; 
      b.className = cls; 
      b.textContent = text;
      
      b.setAttribute('aria-label', label); 
      b.onclick = fn;
      
      nav.appendChild(b); 
      
      return b;
    
    }
    
    btn('arr', 'Previous', '‹', function(){ go(cur-1); });
    
    var dots = cards.map(function(c, i) { 
      
      return btn('pt', 'Item '+(i+1), '', function() { 
        
        go(i); 
      
      }
    
      ); 
    
    }
  
    );

    btn('arr', 'Next', '›', function() { 
      
      go(cur+1); 
    
    }
  
    );

    box.after(nav);

    var w = 0, seen = !('IntersectionObserver' in window), timer = null;

    /* Sukatin lang kapag nag-load o nag-resize, hindi sa bawat lipat */
    function measure() {
      w = cards[0].offsetWidth;
      box.style.height = Math.max.apply(null, cards.map(function(c){ return c.offsetHeight; })) + 56 + 'px';
      draw();
    }

    function draw() {

      cards.forEach(function(c, i){

        var d = ((i-cur)%n+n)%n;
        if (d > n/2) d -= n;

        var a = Math.abs(d), k = Math.min(a,3), far = a > 2;
        var x = Math.sign(d) * [0,.66,1.18,1.5][k] * w;

        c.style.setProperty('--x', x+'px');
        c.style.setProperty('--s', [1,.86,.72,.6][k]);
        c.style.setProperty('--o', far?0:1);
        c.style.setProperty('--dim', [0,.35,.58,.7][k]);
        c.style.setProperty('--z', 10-a);
        /* mag-fade muna bago itago, at huwag nang galawin ang mga nakatago */
        c.style.setProperty('--vd', far ? '.5s' : '0s');
        c.style.visibility = far ? 'hidden' : 'visible';

      });

      dots.forEach(function(d, i) { d.classList.toggle('on', i === cur); });

    }

    /* Auto-slide: tumatakbo lang kapag nakikita sa screen */
    function schedule() {
      clearTimeout(timer);
      if (still || !seen) return;
      timer = setTimeout(function() {
        if (!paused && !document.hidden) go(cur+1);
        else schedule();
      }, ms);
    }

    function go(i) {
      cur = (i+n)%n;
      draw();
      schedule();
    }

    cards.forEach(function(c, i) {

      c.classList.add('cfc');
      c.addEventListener('click', function(e) {
        if (i !== cur) {
          e.preventDefault();
          e.stopPropagation();
          go(i);
        }
      }, true);

      c.addEventListener('focusin', function() { if (i !== cur) go(i); });

    });

    box.addEventListener('touchstart', function(e) { sx = e.touches[0].clientX; paused = true; }, {passive:true});

    box.addEventListener('touchend', function(e){
      var dx = e.changedTouches[0].clientX - sx;
      paused = false;
      if (Math.abs(dx) > 40) go(cur + (dx < 0 ? 1 : -1));
    }, {passive:true});

    box.addEventListener('touchcancel', function(){ paused = false; }, {passive:true});

    [box, nav].forEach(function(el) {
      el.addEventListener('mouseenter', function(){ paused = true; });
      el.addEventListener('mouseleave', function(){ paused = false; });
    });

    var resizeQueued = false;
    addEventListener('resize', function(){
      if (resizeQueued) return;
      resizeQueued = true;
      requestAnimationFrame(function(){ resizeQueued = false; measure(); });
    }, {passive:true});
    addEventListener('load', measure);

    measure();

    if (!seen)
      new IntersectionObserver(function(en){ seen = en[0].isIntersecting; schedule(); }, {threshold:.25}).observe(box);
    else
      schedule();

  }

    var sig = document.querySelector('.sig-grid');

    if (sig && sig.querySelector('.sig-card')) 
        
        takeOver(sig), 
        coverflow(sig, Array.from(sig.querySelectorAll('.sig-card')), 4500);

    var first = document.querySelector('.testi-page');
    var track = document.querySelector('.testi-track');

    /* Card na malinaw na halimbawa lang, hindi totoong customer */
    function sampleCard(c, n){

        c.className = 'testi-card sample';
        c.innerHTML = '<span class="testi-tag">Sample</span><div class="testi-msg">Sample card only. A real customer comment will appear here once it is submitted and approved.</div>' +
            '<div class="testi-who"><div class="testi-name">Sample Customer ' + n + '</div></div>';
    
        return c;
    
    }

    /* Ang tatlong imbentong review sa lumang fallback ay ginagawang Sample */
    var invented = { 
        
        'Isabelle Tan':'Every cup feels considered', 
        'Miguel Santos':'From the crema to the last sip', 
        'Patricia Lim':'It is the kind of coffee shop' 
    
    };

    function honest(cards) {
    
        cards.forEach(function(c, i) {

            var nm = c.querySelector('.testi-name'), msg = c.querySelector('.testi-msg');
            var k = nm && nm.textContent.trim();
            
            if (invented[k] && msg && msg.textContent.indexOf(invented[k]) !== -1) 
                
                sampleCard(c, i+1);
        
        }
    
        );

        while (cards.length < 6) 
            
            cards.push(sampleCard(document.createElement('div'), cards.length+1));
        
        return cards;
    
    }

    if (first) {

        var wrap = first.parentNode, box = document.createElement('div');
        var cards = honest(Array.from(wrap.querySelectorAll('.testi-card')));

        cards.forEach(function(c) { 
            
            box.appendChild(c); 
        
        }
    
        );

        wrap.querySelectorAll('.testi-page, #testiPager').forEach(function(e) { 
            
            e.remove(); 
        
        }
    
        );

        wrap.appendChild(box);

        coverflow(box, cards, 5500);
    
    } else if (track) {

        var list = honest(Array.from(track.querySelectorAll('.testi-card')));

        list.forEach(function(c) { 
            
            track.appendChild(c); 
        
        }
    
        );

        takeOver(track);
        coverflow(track, list, 5500);
    
    }

    /* Glass cards: light follows the pointer */
    document.querySelectorAll('.prop-card').forEach(function(c) {

        c.addEventListener('pointermove', function(e) {

            var r = c.getBoundingClientRect();
            
            c.style.setProperty('--mx', (e.clientX-r.left)+'px');
            c.style.setProperty('--my', (e.clientY-r.top)+'px');
        
        }
    
        );

    }

    );

}

)

();

</script>

<?php
/* ═══ YOUR PERFECT CUP AWAITS (bagong design) ═══ */
$pcBranch = $branch ?? 'laguna';
$pcCounts = $branchCounts ?? [];
$pcTop    = (!empty($signature) && (int)($signature[0]['units_sold'] ?? 0) > 0) ? $signature[0] : null;
?>
<template id="pcTpl">
<section class="pc" id="perfect-cup">

    <div class="pc-scene">
        <div class="pc-move">
            <img src="cta-scene.webp" width="1920" height="1000" alt="A SIPPERÉ latte on black marble with coffee beans and a golden kettle" loading="lazy">
            <svg class="pc-steam" viewBox="0 0 120 160" aria-hidden="true">
                <path d="M38 155C16 128 58 108 38 80S52 36 42 14"/>
                <path d="M62 158C86 126 40 108 64 76S50 30 66 6"/>
                <path d="M86 155C68 130 104 106 84 82S96 42 84 22"/>
            </svg>
        </div>
        <?php if ($pcTop): ?>
        <div class="pc-float"><i>★</i><div><small><?= htmlspecialchars(ucfirst($pcBranch)) ?> best seller</small><strong><?= htmlspecialchars($pcTop['name']) ?></strong></div></div>
        <?php endif; ?>
    </div>

    <div class="pc-panel">
        <span class="pc-pill"><i></i>Ready when you are</span>
        <h2>Your Perfect Cup <em>Awaits.</em></h2>
        <p>Browse the full menu across both branches and order in a few taps — pulled fresh the moment you check out.</p>

        <div class="pc-branches">
            <?php foreach (['laguna' => 'Laguna', 'manila' => 'Manila'] as $k => $label): ?>
            <a href="?branch=<?= $k ?>#perfect-cup" class="<?= $pcBranch === $k ? 'sel' : '' ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0z"/><circle cx="12" cy="10" r="3"/></svg>
                <span><?= $label ?><?php if (isset($pcCounts[$k])): ?><small><?= (int)$pcCounts[$k] ?> menu items</small><?php endif; ?></span>
            </a>
            <?php endforeach; ?>
        </div>

        <div class="pc-btns">
            <a href="menu.php" class="pc-btn main">Explore the Menu
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M12 5l7 7-7 7"/></svg></a>
            <a href="order-type.php" class="pc-btn">Order Now</a>
        </div>
    </div>

</section>
</template>

<style>

    .pc {
        
        position:relative;
        z-index:1;
        max-width:1240px;
        width:calc(100% - 32px);
        margin:0 auto 96px;
        aspect-ratio:1920/1000;
        border-radius:32px;
        background:#0c0806;
        border:1px solid rgba(240,215,142,.3);
        box-shadow:0 60px 100px -50px #000;
        isolation:isolate
    
    }

    .pc-scene {
        
        position:absolute;
        inset:0;
        border-radius:inherit;
        overflow:hidden
    
    }

    .pc-move {
        
        position:absolute;
        inset:0;
        scale:1.04;
        transition:transform .6s cubic-bezier(.2,.8,.2,1),scale 2.2s cubic-bezier(.2,.8,.2,1)
    
    }

    .pc.in .pc-move {
        
        scale:1.015
    
    }

    .pc-move img {

        display:block;
        width:100%;
        height:100%;
        object-fit:cover

    }

    .pc-steam {

        position:absolute;
        left:67%;
        width:12%;
        bottom:53%;
        height:30%;
        overflow:visible;
        pointer-events:none

    }

    .pc-steam path {

        fill:none;
        stroke:#fdf6e4;
        stroke-width:5;
        stroke-linecap:round;
        filter:blur(5px);
        opacity:0;
        animation:pcWisp 4.8s ease-in-out infinite

    }

    .pc-steam path:nth-child(2) {

        animation-delay:1.6s;
        stroke-width:7

    }

    .pc-steam path:nth-child(3) {

        animation-delay:3.2s

    }

    @keyframes pcWisp {

        0% {

            opacity:0;
            translate:0 20px

        }

        35% {

            opacity:.32

        }

        100% {

            opacity:0;
            translate:8px -36px

        }

    }

    .pc-panel,.pc-float {

        border:1px solid rgba(255,240,205,.22);
        background:rgba(28,18,11,.46);
        backdrop-filter:blur(26px) saturate(160%);
        -webkit-backdrop-filter:blur(26px) saturate(160%);
        box-shadow:inset 0 1px 0 rgba(255,250,230,.22),0 30px 60px -30px #000

    }

    .pc-panel {

        position:absolute;
        left:28px;
        top:50%;
        translate:0 -50%;
        width:44%;
        padding:34px 34px 32px;
        border-radius:26px

    }

    .pc-panel>* {

        opacity:0;
        translate:0 22px;
        transition:opacity .8s,translate .8s cubic-bezier(.2,.8,.2,1)

    }

    .pc.in .pc-panel>* {

        opacity:1;
        translate:0 0

    }

    .pc.in .pc-panel>:nth-child(2) {

        transition-delay:.08s

    }

    .pc.in .pc-panel>:nth-child(3) {

        transition-delay:.16s

    }

    .pc.in .pc-panel>:nth-child(4) {

        transition-delay:.24s

    }

    .pc.in .pc-panel>:nth-child(5) {

        transition-delay:.32s

    }

    .pc-pill {

        display:inline-flex;
        align-items:center;
        gap:9px;
        padding:6px 14px;
        border-radius:40px;
        border:1px solid rgba(255,240,205,.2);
        background:rgba(255,248,225,.08);
        font-size:10.5px;
        letter-spacing:.2em;
        text-transform:uppercase;
        color:#f0ead8

    }

    .pc-pill i {

        width:7px;
        height:7px;
        border-radius:50%;
        background:#8fc66e;
        animation:pcBlink 2s ease-in-out infinite

    }

    @keyframes pcBlink {

        50% {

            opacity:.35

        }

    }

    .pc h2 {

        font:600 clamp(26px,3.3vw,42px)/1.18 var(--serif);
        color:#f6efdc;
        margin:16px 0 10px

    }

    .pc h2 em {

        display:block;
        font-family:var(--disp);
        font-style:italic;
        font-size:1.34em;
        line-height:1.05;
        color:#e6c777

    }

    .pc-panel p {

        font-size:14px;
        line-height:1.75;
        font-weight:300;
        color:#e4dac2;
        margin-bottom:18px

    }

    .pc-branches {

        display:grid;
        grid-template-columns:1fr 1fr;
        gap:10px;
        margin-bottom:18px

    }

    .pc-branches a {

        display:flex;
        align-items:center;
        gap:10px;
        padding:11px 14px;
        border-radius:16px;
        border:1px solid rgba(255,240,205,.16);
        background:rgba(255,248,225,.05);
        text-decoration:none;
        color:#f0ead8;
        font-size:14px;
        font-weight:500;
        transition:background .3s,border-color .3s,translate .3s

    }

    .pc-branches a:hover {

        background:rgba(255,248,225,.12);
        translate:0 -2px

    }

    .pc-branches a.sel {

        border-color:#e6c777;
        background:rgba(230,199,119,.18)

    }

    .pc-branches svg {

        width:19px;
        height:19px;
        flex:none;
        color:#e6c777

    }

    .pc-branches small {

        display:block;
        font-size:11px;
        font-weight:300;
        color:#c9bea2

    }

    .pc-btns {

        display:flex;
        flex-wrap:wrap;
        gap:10px

    }

    .pc-btn {

        position:relative;
        overflow:hidden;
        flex:1 1 150px;
        display:inline-flex;
        align-items:center;
        justify-content:center;
        gap:10px;
        height:52px;
        padding:0 24px;
        border-radius:40px;
        border:1px solid rgba(255,240,205,.32);
        background:rgba(255,248,225,.1);
        backdrop-filter:blur(14px);
        -webkit-backdrop-filter:blur(14px);
        box-shadow:inset 0 1px 0 rgba(255,255,255,.28),0 14px 28px -16px #000;
        text-decoration:none;
        font-size:13px;
        font-weight:600;
        letter-spacing:.04em;
        color:#f6efdc;
        transition:background .3s,border-color .3s,translate .3s cubic-bezier(.2,.8,.2,1),box-shadow .3s

    }

    .pc-btn.main {

        flex-grow:1.6;
        background:rgba(232,200,115,.86);
        border-color:#f8e7ae;
        color:#211803

    }

    .pc-btn svg {

        width:16px;
        height:16px;
        transition:translate .3s

    }

    .pc-btn::after {

        content:'';
        position:absolute;
        top:0;
        bottom:0;
        left:-40%;
        width:18%;
        background:rgba(255,255,255,.3);
        filter:blur(6px);
        transform:skewX(-20deg);
        transition:left .7s

    }

    .pc-btn:hover {

        translate:0 -3px;
        border-color:#fbeebc;
        box-shadow:inset 0 1px 0 rgba(255,255,255,.45),0 0 30px -6px rgba(230,199,119,.6)

    }

    .pc-btn:hover::after {

        left:130%

    }

    .pc-btn:hover svg {

        translate:4px 0

    }

    .pc-float {

        position:absolute;
        right:22px;
        top:22px;
        display:flex;
        align-items:center;
        gap:12px;
        padding:10px 20px 10px 10px;
        border-radius:40px;
        animation:pcBob 6s ease-in-out infinite

    }

    .pc-float i {

        width:36px;
        height:36px;
        border-radius:50%;
        display:grid;
        place-items:center;
        background:#e6c777;
        color:#211803;
        font-style:normal

    }

    .pc-float small {

        display:block;
        font-size:9.5px;
        letter-spacing:.18em;
        text-transform:uppercase;
        color:#c9bea2

    }

    .pc-float strong {

        display:block;
        font-size:13px;
        font-weight:500;
        color:#f6efdc

    }

    @keyframes pcBob {

        50% {

            translate:0 -8px

        }

    }

    @media(max-width:1120px) {

        .pc {

            aspect-ratio:auto;
            display:flex;
            flex-direction:column;
            max-width:720px

        }

        .pc-scene {

            position:relative;
            inset:auto;
            aspect-ratio:1920/1000;
            border-radius:31px 31px 0 0

        }

        .pc-panel {

            position:relative;
            left:auto;
            top:auto;
            translate:none;
            width:auto;
            margin:-24px 12px 12px;
            padding:28px 22px;
            text-align:center

        }

        .pc-panel .pc-branches a {

            justify-content:center;
            text-align:left

        }

        .pc-float {

            right:12px;
            top:12px

        }

    }

    @media(max-width:480px) {

        .pc-branches {

            grid-template-columns:1fr

        }

        .pc-btn {

            flex-basis:100%;
            height:52px;
            min-height:52px

        }

        .pc-float {

            display:none

        }

    }

    @media(prefers-reduced-motion:reduce) {

        .pc-steam {

            display:none

        }

        .pc-float,.pc-pill i {

            animation:none

        }

        .pc-panel>* {

            opacity:1;
            translate:none;
            transition:none

        }

    }
</style>

<script>

    (function() {
        
        var old = document.querySelector('.cta-wrap'), tpl = document.getElementById('pcTpl');
        
        if (!old || !tpl) 
            
            return;
        
        var box = tpl.content.firstElementChild;
        
        old.replaceWith(box);

        if ('IntersectionObserver' in window) {
            
            var io = new IntersectionObserver(function(e) { 
                
                if (e[0].isIntersecting) { 
                    
                    box.classList.add('in'); 
                    io.disconnect(); 
                
                } 
            
            }, {
                
            threshold:.2
        
            }
        
            );

            io.observe(box);
        
        } else box.classList.add('in');

        var move = box.querySelector('.pc-move');
        
        if (matchMedia('(hover:hover) and (prefers-reduced-motion:no-preference)').matches) {
            
            var queued = false, last = null;
            
            box.addEventListener('pointermove', function(e) {
                
                last = e;
                
                if (queued) 
                    
                    return;
                
                queued = true;
                
                requestAnimationFrame(function() {
                    
                    queued = false;
                    
                    if (!last) 
                        
                        return;
                    
                    var r = box.getBoundingClientRect(), x = (last.clientX-r.left)/r.width-.5, y = (last.clientY-r.top)/r.height-.5;
                    
                    move.style.transform = 'translate3d('+(-x*10).toFixed(1)+'px,'+(-y*6).toFixed(1)+'px,0)';
                
                }
            
                );

            }
        
            );

            box.addEventListener('pointerleave', function() { 
                
                last = null; 
                
                move.style.transform = ''; 
            
            }
        
            );

        }

        if (location.hash === '#perfect-cup') 
            
            box.scrollIntoView();
    
    }

    )
    
    ();

</script>