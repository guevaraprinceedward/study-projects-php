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
} catch (Throwable $e) { error_log($e->getMessage()); }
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
        <img src="<?= htmlspecialchars($p['image']) ?>" alt="<?= htmlspecialchars($p['name']) ?>" onerror="this.style.display='none'">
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
    if (!grid || !grid.querySelector('.sig-card')) return;
    grid.appendChild(document.getElementById('moreSig').content);
    var note = grid.previousElementSibling.querySelector('p');
    if (note) note.textContent = note.textContent.replace('The three most-ordered', 'The most-ordered');
})();
</script>

<style>
/* ── COVERFLOW ── */
.cf.cf{display:block;position:relative;max-width:none;overflow:hidden;touch-action:pan-y}
.cf>.cfc{position:absolute!important;top:20px;left:50%;width:min(373px,82vw);margin:0;cursor:pointer;
 transform:translateX(calc(-50% + var(--x))) scale(var(--s))!important;opacity:var(--o)!important;z-index:var(--z);filter:brightness(var(--b));
 transition:transform .7s var(--ease),opacity .7s,filter .7s!important;transition-delay:0s!important}
.testi-card.cfc{height:310px;display:flex;flex-direction:column}
.cfc .testi-msg{display:-webkit-box;-webkit-line-clamp:5;-webkit-box-orient:vertical;overflow:hidden;min-height:0}
.cfc .testi-who{margin-top:auto}
.cf-nav{display:flex;justify-content:center;align-items:center;gap:14px;margin-top:8px}
.cf-nav .arr{width:42px;height:42px;border-radius:50%;border:0;background:var(--cream);color:#1a1400;font-size:22px;cursor:pointer}
.cf-nav .pt{width:8px;height:8px;padding:0;border:0;border-radius:50%;background:var(--cream);opacity:.45;cursor:pointer;transition:.3s}
.cf-nav .pt.on{background:var(--gold);opacity:1;transform:scale(1.4)}

/* ── SECTION HEADINGS: eyebrow always on its own line ── */
.section-hd .section-eyebrow{display:flex}

/* ── SIGNATURE: one fixed card size ── */
.sig-card.cfc{width:min(372px,82vw);height:570px;display:flex;flex-direction:column}
.sig-card.cfc .sig-media{height:337px;aspect-ratio:auto;flex:none}
.sig-card.cfc .sig-body{flex:1;display:flex;flex-direction:column;padding:20px 12px 24px}
.sig-card.cfc .sig-name{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sig-card.cfc .sig-desc{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;height:3.4em;min-height:0}
.sig-card.cfc .sig-foot{margin-top:auto}

/* ── DETAILS: premium glass ── */
.colonnade:has(.props-grid)>:not(.cn-body),.cn-body:has(.props-grid)>.pilaster{display:none}
.cn-body:has(.props-grid){padding:14px 0}
.cn-body:has(.props-grid)::before{content:'';position:absolute;inset:-120px -60px;pointer-events:none;background:radial-gradient(closest-side,rgba(201,168,76,.13),transparent)}
.props-grid{gap:28px;background:none;border:0;position:relative}
.props-grid .prop-card,.props-grid .prop-card:last-child{border:1px solid transparent;border-radius:200px 200px 18px 18px;padding:54px 34px 48px;overflow:hidden;translate:0 0;
 background:radial-gradient(260px circle at var(--mx,50%) var(--my,0%),rgba(255,222,140,.13),transparent 70%) padding-box,
 linear-gradient(170deg,rgba(48,39,22,.85),rgba(14,11,7,.92)) padding-box,
 linear-gradient(165deg,#f5dc92,rgba(201,168,76,.18) 35%,rgba(201,168,76,.12) 70%,#a8852f) border-box;
 backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);box-shadow:0 40px 70px -40px #000;
 transition:translate .6s var(--ease),box-shadow .6s,opacity .7s,transform .7s}
.prop-card::before{content:'';position:absolute;inset:9px;border:1px solid rgba(230,199,119,.22);border-radius:200px 200px 11px 11px;pointer-events:none}
.prop-card::after{content:'';position:absolute;top:0;bottom:0;left:-70%;width:45%;background:linear-gradient(100deg,transparent,rgba(255,240,200,.09),transparent);transform:skewX(-18deg);transition:left .9s var(--ease);pointer-events:none}
.prop-card:hover::after{left:130%}
.props-grid .prop-card:hover{translate:0 -12px;box-shadow:0 50px 80px -40px #000,0 0 50px -12px rgba(201,168,76,.4)}
.prop-num{display:none}
.props-grid .prop-icon{position:relative;width:92px;height:92px;margin:0 auto 30px;border:0;color:#2a1f06;background:linear-gradient(145deg,#f8e4a6,#c9a84c 55%,#7d611f);box-shadow:inset 0 2px 3px rgba(255,255,255,.6),0 14px 30px -10px rgba(201,168,76,.6);transform:none}
.prop-icon::after{content:'';position:absolute;inset:-9px;border-radius:50%;border:1px dashed rgba(230,199,119,.55);transition:rotate 1.2s var(--ease)}
.prop-card:hover .prop-icon::after{rotate:90deg}
.prop-icon svg{width:34px;height:34px;stroke-width:1.3}
.props-grid h4{font-size:19px;margin-bottom:0}
.props-grid h4::after{content:'◆';display:block;width:54px;margin:16px auto;font-size:8px;line-height:1;color:var(--gold-bright);background:linear-gradient(var(--gold-dim),var(--gold-dim)) left/18px 1px no-repeat,linear-gradient(var(--gold-dim),var(--gold-dim)) right/18px 1px no-repeat;transition:width .5s var(--ease)}
.prop-card:hover h4::after{width:100px}
.props-grid p{font-size:14.5px;color:rgba(240,234,216,.76)}

/* ── PILLARS: fluted Ionic columns ── */
.story-fig .pilaster{width:58px;border:0;margin:0 14px;background:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='58' height='10' preserveAspectRatio='none'%3E%3Cdefs%3E%3ClinearGradient id='g'%3E%3Cstop stop-color='%23241b0a'/%3E%3Cstop offset='.4' stop-color='%23f3da94'/%3E%3Cstop offset='1' stop-color='%23302408'/%3E%3C/linearGradient%3E%3C/defs%3E%3Cpath fill='url(%23g)' d='M8 0h42v10H8z'/%3E%3Cpath stroke='%23000' stroke-opacity='.45' stroke-width='3' d='M14 0v10M22 0v10M30 0v10M38 0v10M45 0v10'/%3E%3C/svg%3E") center/58px 10px repeat-y}
.story-fig .pilaster::before,.story-fig .pilaster::after{left:-8px;right:-8px;height:38px;border-radius:0;box-shadow:none;background:center/100% 100% no-repeat}
.story-fig .pilaster::before{top:-18px;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 74 38' preserveAspectRatio='none'%3E%3Cpath fill='%23d9b95a' d='M2 0h70v8H2zM10 8h54v16H10zM16 26h42v5H16zM18 33h38v5H18z'/%3E%3Cg fill='%23d9b95a' stroke='%233a2c0e' stroke-width='2'%3E%3Ccircle cx='12' cy='18' r='10'/%3E%3Ccircle cx='62' cy='18' r='10'/%3E%3Ccircle cx='12' cy='18' r='4'/%3E%3Ccircle cx='62' cy='18' r='4'/%3E%3C/g%3E%3C/svg%3E")}
.story-fig .pilaster::after{bottom:-18px;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 74 38' preserveAspectRatio='none'%3E%3Cg fill='%23b8943f' stroke='%23f0d78e'%3E%3Crect x='14' y='1' width='46' height='7' rx='3'/%3E%3Crect x='10' y='11' width='54' height='11' rx='5'/%3E%3Cpath d='M6 24h62v5H6zM1 30h72v7H1z'/%3E%3C/g%3E%3C/svg%3E")}
.story-media{box-shadow:0 0 0 8px #0d0508,0 0 0 9px var(--gold),0 0 90px -10px rgba(201,168,76,.35)}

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

/* Coverflow carousel */
function coverflow(box, cards, ms){
  var n = cards.length, cur = 0, paused = false, sx = null;
  box.classList.add('cf');
  box.removeAttribute('data-reveal');
  var nav = document.createElement('div');
  nav.className = 'cf-nav';
  function btn(cls, label, text, fn){
    var b = document.createElement('button');
    b.type = 'button'; b.className = cls; b.textContent = text;
    b.setAttribute('aria-label', label); b.onclick = fn;
    nav.appendChild(b); return b;
  }
  btn('arr', 'Previous', '‹', function(){ go(cur-1); });
  var dots = cards.map(function(c, i){ return btn('pt', 'Item '+(i+1), '', function(){ go(i); }); });
  btn('arr', 'Next', '›', function(){ go(cur+1); });
  box.after(nav);
  function draw(){
    var w = cards[0].offsetWidth;
    box.style.height = Math.max.apply(null, cards.map(function(c){ return c.offsetHeight; })) + 56 + 'px';
    cards.forEach(function(c, i){
      var d = ((i-cur)%n+n)%n; if (d > n/2) d -= n;
      var a = Math.abs(d), far = a > 2;
      var x = Math.sign(d) * [0,.66,1.18,1.5][Math.min(a,3)] * w;
      [['--x',x+'px'],['--s',[1,.86,.72,.6][Math.min(a,3)]],['--o',far?0:1],['--b',[1,.65,.42,.3][Math.min(a,3)]],['--z',10-a]]
        .forEach(function(p){ c.style.setProperty(p[0], p[1]); });
      c.style.visibility = far ? 'hidden' : 'visible';
    });
    dots.forEach(function(d, i){ d.classList.toggle('on', i === cur); });
  }
  function go(i){ cur = (i+n)%n; draw(); }
  cards.forEach(function(c, i){
    c.classList.add('cfc');
    c.addEventListener('click', function(e){ if (i !== cur) { e.preventDefault(); e.stopPropagation(); go(i); } }, true);
    c.addEventListener('focusin', function(){ go(i); });
  });
  box.addEventListener('touchstart', function(e){ sx = e.touches[0].clientX; paused = true; }, {passive:true});
  box.addEventListener('touchend', function(e){
    var dx = e.changedTouches[0].clientX - sx; paused = false;
    if (Math.abs(dx) > 40) go(cur + (dx < 0 ? 1 : -1));
  });
  [box, nav].forEach(function(el){
    el.addEventListener('mouseenter', function(){ paused = true; });
    el.addEventListener('mouseleave', function(){ paused = false; });
  });
  addEventListener('resize', draw);
  addEventListener('load', draw);
  draw();
  if (!still) setInterval(function(){ if (!paused && !document.hidden) go(cur+1); }, ms);
}

var sig = document.querySelector('.sig-grid');
if (sig && sig.querySelector('.sig-card')) coverflow(sig, Array.from(sig.querySelectorAll('.sig-card')), 4500);

var first = document.querySelector('.testi-page');
if (first) {
  var wrap = first.parentNode, box = document.createElement('div');
  var cards = Array.from(wrap.querySelectorAll('.testi-card'));
  /* Placeholders, shown only while there are fewer than 6 reviews */
  ['Ang sarap ng timpla, hindi nakakasawa.','Tahimik at maaliwalas, perfect pang-review.','Mabait ang barista at mabilis ang order.'].forEach(function(t){
    if (cards.length >= 6) return;
    var c = document.createElement('div');
    c.className = 'testi-card';
    c.innerHTML = '<div class="testi-msg">“'+t+'”</div><div class="testi-who"><div class="testi-name">Sample review</div></div>';
    cards.push(c);
  });
  cards.forEach(function(c){ box.appendChild(c); });
  wrap.querySelectorAll('.testi-page, #testiPager').forEach(function(e){ e.remove(); });
  wrap.appendChild(box);
  coverflow(box, cards, 5500);
}

/* Glass cards: light follows the pointer */
document.querySelectorAll('.prop-card').forEach(function(c){
  c.addEventListener('pointermove', function(e){
    var r = c.getBoundingClientRect();
    c.style.setProperty('--mx', (e.clientX-r.left)+'px');
    c.style.setProperty('--my', (e.clientY-r.top)+'px');
  });
});
})();
</script>