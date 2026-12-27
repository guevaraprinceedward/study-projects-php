<?php

    require_once __DIR__ . '/feat-core.php';

    $STATUS = ['new' => 'New', 'reviewed' => 'Reviewed', 'resolved' => 'Resolved'];

    handle( [

        'respond' => function () use ($STATUS, $ME) {
            
            require_manager();
            [$w, $p] = scope('branch');
            
            $f = one(
                
                " SELECT id 
                  FROM ft_feedback 
                  WHERE id = ? 
                  AND $w", array_merge([in_int('id')], $p)
                  
            );

            if (!$f) 
                
                throw new UserError('Feedback not found.');

            $status = in_choice('status', $STATUS);
            $reply = in_str('response', 2000, false);
            
            run(
                
                ' UPDATE ft_feedback 
                  SET status = ?, response = ?, responded_by = ? 
                  WHERE id = ?', [$status, $reply, $ME['name'], (int)$f['id']]
                  
            );

            return 'Feedback updated.';
        
        },

    ]
    
    );

    $tab = get_choice('tab', ['inbox' => 1, 'reports' => 1], 'inbox');

    [$w, $p] = ['1=1', []]; // lahat ng naka-login ay nakakakita

    $branchName = fn($b) => BRANCHES[$b] ?? ucfirst((string)$b);
    $avg = fn($v) => $v === null ? '—' : number_format((float)$v, 2);
    
    $stars = function ($n) {
        
        $n = (int)$n;
        $out = '<span class="fb-stars" role="img" aria-label="' . $n . ' out of 5">';
        
        for ($i = 1; $i <= 5; $i++) 
            
            $out .= '<i class="' . ($i <= $n ? 'on' : '') . '">★</i>';
        
        return $out . '</span>';
    
    };
    
    $chip = fn($text, $tone) => '<span class="fb-chip ' . $tone . '">' . e($text) . '</span>';

    if ($tab === 'inbox') {

        $filters = ['all' => 'All', 'complaints' => 'Complaints'] + $STATUS;
        $f = get_choice('show', $filters, 'all');

        $extra = ''; $args = $p;

        if ($f === 'complaints')
            
            $extra = ' AND is_complaint = 1';
        
        elseif ($f !== 'all') {
            
            $extra = ' AND status = ?'; $args[] = $f;
        
        }

        $list = all("SELECT * FROM ft_feedback WHERE $w $extra ORDER BY id DESC LIMIT 100", $args);

        $c = one("SELECT COUNT(*) n, SUM(is_complaint) complaints,
                         SUM(CASE WHEN status = 'new' THEN 1 ELSE 0 END) s_new,
                         SUM(CASE WHEN status = 'reviewed' THEN 1 ELSE 0 END) s_reviewed,
                         SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END) s_resolved
                  FROM ft_feedback WHERE $w", $p);

        $counts = [
            
            'all' => (int)($c['n'] ?? 0), 
            'complaints' => (int)($c['complaints'] ?? 0),
            'new' => (int)($c['s_new'] ?? 0), 
            'reviewed' => (int)($c['s_reviewed'] ?? 0), 'resolved' => (int)($c['s_resolved'] ?? 0),
        
        ];

    } else {

        $from = get_date('from', date('Y-m-01'));
        $to = get_date('to', date('Y-m-d'));

        $args = array_merge([$from, $to], $p);
        $where = "DATE(created_at) BETWEEN ? AND ? AND $w";

        $s = one("SELECT COUNT(*) n, AVG(rating) overall, AVG(service_rating) service, AVG(product_rating) product, SUM(is_complaint) complaints, SUM(CASE WHEN rating >= 4 THEN 1 ELSE 0 END) happy, SUM(CASE WHEN status <> 'resolved' AND is_complaint = 1 THEN 1 ELSE 0 END) open_c
                  FROM ft_feedback WHERE $where", $args);

        $n = (int)$s['n'];
        $happy = $n ? (int)round($s['happy'] / $n * 100) : 0;

        $dist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];

        foreach (all("SELECT rating, COUNT(*) n FROM ft_feedback WHERE $where GROUP BY rating", $args) as $d)
            
            if (isset($dist[(int)$d['rating']])) 
                
                $dist[(int)$d['rating']] = (int)$d['n'];

        $byBranch = all("SELECT branch, COUNT(*) n, AVG(rating) a, AVG(service_rating) sv, SUM(is_complaint) c
                         FROM ft_feedback WHERE $where GROUP BY branch", $args);

        $products = all("SELECT product_name, COUNT(product_rating) n, AVG(product_rating) a
                         FROM ft_feedback WHERE $where AND product_rating IS NOT NULL
                         GROUP BY product_name ORDER BY a ASC", $args);

    }

    layout_start('Customer Feedback');

?>
<style>

    body, #mainContent {
        
        background-color: #0e0f0c;
        background-image: none;
    
    }

    #sidebar, .topbar {
        
        background-image: none;
    
    }


    .fb {

        --glass: rgba(255, 255, 255, .055);
        --glass2: rgba(255, 255, 255, .035);
        --line: rgba(255, 255, 255, .11);
        --line2: rgba(255, 255, 255, .2);
        --gold: #d4b46a;
        --goldsoft: rgba(212, 180, 106, .14);
        --goldline: rgba(212, 180, 106, .5);
        --text: #f4f0e3;
        --dim: #a9a693;
        --red: #f29393;
        --green: #93cc7a;
        --serif: 'Cormorant Garamond', serif;
        --sans: 'Jost', sans-serif;
        --ease: cubic-bezier(.22, 1, .36, 1);

        position: relative;
        isolation: isolate;
        display: flex;
        flex-direction: column;
        justify-content: center;
        gap: 16px;
        width: 100%;
        max-width: 1120px;
        margin: 0 auto;
        color: var(--text);
        font-family: var(--sans);
        text-align: left;

    }

    .fb *, .fb *::before, .fb *::after {
        
        box-sizing: border-box;
        margin: 0;
        padding: 0;
        min-width: 0;
    
    }

    .fb [hidden] {
        
        display: none !important;
    
    }

    /* solid na hugis sa likod para lumitaw ang glass */

    .fb-deco {

        position: fixed;
        inset: 0;
        z-index: -1;
        pointer-events: none;
        overflow: hidden;

    }

    .fb-deco i {

        position: absolute;
        border-radius: 50%;
        filter: blur(70px);

    }

    .fb-deco i:nth-child(1) {

        width: 340px;
        height: 340px;
        top: 12%;
        left: 22%;
        background: rgba(212, 180, 106, .17);

    }

    .fb-deco i:nth-child(2) {

        width: 300px;
        height: 300px;
        bottom: 4%;
        right: 12%;
        background: rgba(147, 204, 122, .11);

    }

    .fb-deco i:nth-child(3) {

        width: 220px;
        height: 220px;
        top: 45%;
        left: 52%;
        background: rgba(212, 180, 106, .09);

    }


    .fb .fb-glass {

        background: var(--glass);
        border: 1px solid var(--line);
        border-top-color: var(--line2);
        border-radius: 26px;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .09), 0 30px 60px -36px #000;
        -webkit-backdrop-filter: blur(30px) saturate(170%);
        backdrop-filter: blur(30px) saturate(170%);

    }

    /* header */

    .fb .fb-head {

        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 12px;
        text-align: center;

    }

    .fb .fb-head h2 {

        font: 700 36px/1.1 var(--serif);
        color: var(--text);
        border: 0;

    }

    .fb .fb-head h2::after {

        display: none;

    }

    .fb .fb-head p {

        font-size: 13px;
        color: var(--dim);

    }

    .fb .fb-bar {

        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: center;
        gap: 10px;

    }

    .fb .fb-seg {

        display: inline-flex;
        gap: 4px;
        padding: 4px;
        border: 1px solid var(--line);
        border-radius: 99px;
        background: var(--glass2);
        -webkit-backdrop-filter: blur(18px);
        backdrop-filter: blur(18px);

    }

    .fb .fb-seg a {

        display: flex;
        align-items: center;
        justify-content: center;
        height: 36px;
        padding: 0 20px;
        border: 1px solid transparent;
        border-radius: 99px;
        font-size: 12.5px;
        color: var(--dim);
        text-decoration: none;
        white-space: nowrap;

    }

    .fb .fb-seg a.on {

        background: var(--goldsoft);
        border-color: var(--goldline);
        color: var(--gold);

    }

    .fb .fb-btn {

        display: inline-flex !important;
        align-items: center;
        justify-content: center !important;
        gap: 8px;
        width: auto !important;
        height: 44px;
        padding: 0 20px !important;
        margin: 0 !important;
        border: 1px solid var(--line2) !important;
        border-radius: 99px !important;
        background: var(--glass) !important;
        color: var(--text) !important;
        font: 500 12.5px var(--sans) !important;
        letter-spacing: .02em;
        text-transform: none !important;
        text-decoration: none;
        white-space: nowrap;
        cursor: pointer;
        transition: border-color .2s, transform .2s var(--ease);

    }

    .fb .fb-btn:hover {

        border-color: var(--goldline) !important;
        transform: translateY(-1px);

    }

    .fb .fb-btn.gold {

        background: var(--gold) !important;
        border-color: var(--gold) !important;
        color: #19150a !important;
        font-weight: 600 !important;

    }

    .fb :is(a, button, input, select, textarea):focus-visible {

        outline: 2px solid var(--gold);
        outline-offset: 2px;

    }


    .fb .fb-stars {

        display: inline-flex;
        gap: 2px;
        font-size: 13px;
        line-height: 1;
    }


    .fb .fb-stars i {

        font-style: normal;
        color: rgba(255, 255, 255, .16);

    }

    .fb .fb-stars i.on {

        color: var(--gold);

    }

    .fb .fb-chip {

        display: inline-flex;
        align-items: center;
        height: 22px;
        padding: 0 10px;
        border-radius: 99px;
        border: 1px solid var(--line2);
        font-size: 10px;
        font-weight: 600;
        letter-spacing: .1em;
        text-transform: uppercase;
        white-space: nowrap;
        color: var(--dim);

    }

    .fb .fb-chip.warn {

        color: var(--gold);
        border-color: var(--goldline);
        background: var(--goldsoft);

    }

    .fb .fb-chip.good {

        color: var(--green);
        border-color: rgba(147, 204, 122, .4);
        background: rgba(147, 204, 122, .1);
    
    }

    .fb .fb-chip.bad {
        
        color: var(--red);
        border-color: rgba(242, 147, 147, .4);
        background: rgba(242, 147, 147, .1);
    
    }

    .fb .fb-label {
        
        display: block;
        font-size: 10.5px;
        font-weight: 600;
        letter-spacing: .16em;
        text-transform: uppercase;
        color: var(--dim);
    
    }

    /* ── INBOX: isang feedback bawat page ── */

    .fb .fb-deck {
        
        display: flex;
        flex-direction: column;
        gap: 14px;
    
    }

    .fb .fb-tools {
        
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: center;
        gap: 10px;
    
    }

    .fb .fb-search {
        
        width: 300px !important;
        max-width: 100% !important;
        height: 40px;
        margin: 0 !important;
        padding: 0 18px !important;
        border: 1px solid var(--line) !important;
        border-radius: 99px !important;
        background: var(--glass) !important;
        color: var(--text) !important;
        font: 13px var(--sans) !important;
    
    }

    .fb .fb-filters {
        
        display: flex;
        flex-wrap: wrap;
        justify-content: center;
        gap: 6px;
    
    }

    .fb .fb-filters a {
        
        display: inline-flex;
        align-items: center;
        gap: 7px;
        height: 36px;
        padding: 0 14px;
        border: 1px solid var(--line);
        border-radius: 99px;
        background: var(--glass2);
        font-size: 12px;
        color: var(--dim);
        text-decoration: none;
    
    }

    .fb .fb-filters a b {
        
        font-weight: 600;
        font-size: 11px;
        color: var(--text);
    
    }

    .fb .fb-filters a.on {
        
        background: var(--goldsoft);
        border-color: var(--goldline);
        color: var(--gold);
    
    }

    /* coverflow: nasa harap ang isa, nasa likod ang iba */

    .fb .fb-stage {
        
        position: relative;
        height: 470px;
        overflow: hidden;
        --step1: 215px;
        --step2: 375px;
    
    }

    .fb .fb-slide {

        position: absolute;
        top: 15px;
        left: 50%;
        display: flex;
        flex-direction: column;
        gap: 12px;
        width: 440px;
        height: 440px;
        margin-left: -220px !important;
        padding: 28px 30px 22px;
        text-align: left;
        border: 1px solid var(--line2);
        border-radius: 30px;
        background: rgba(39, 40, 32, .9);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .12), 0 34px 60px -28px #000;
        -webkit-backdrop-filter: blur(30px) saturate(170%);
        backdrop-filter: blur(30px) saturate(170%);
        transition: transform .55s var(--ease), filter .55s, opacity .55s;

    }

    .fb .fb-slide > * {

        transition: opacity .4s;

    }

    .fb .fb-slide[data-pos="0"] {

        z-index: 5;
        border-color: var(--goldline);

    }

    .fb .fb-slide[data-pos="-1"] {

        z-index: 4;
        transform: translateX(calc(var(--step1) * -1)) scale(.87);

    }

    .fb .fb-slide[data-pos="1"] {

        z-index: 4;
        transform: translateX(var(--step1)) scale(.87);

    }

    .fb .fb-slide[data-pos="-2"] {

        z-index: 3;
        transform: translateX(calc(var(--step2) * -1)) scale(.74);

    }

    .fb .fb-slide[data-pos="2"] {

        z-index: 3;
        transform: translateX(var(--step2)) scale(.74);

    }

    .fb .fb-slide:not([data-pos="0"]) {

        cursor: pointer;
        filter: brightness(.72);

    }

    .fb .fb-slide:not([data-pos="0"]) > * {

        opacity: .55;
        pointer-events: none;

    }

    .fb .fb-slide:is([data-pos="-2"], [data-pos="2"]) {

        filter: brightness(.5);

    }


    .fb .fb-top {

        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;

    }

    .fb .fb-stars.big {

        font-size: 19px;
        gap: 3px;

    }

    .fb .fb-tags {

        display: flex;
        flex-wrap: wrap;
        justify-content: flex-end;
        gap: 6px;

    }

    .fb .fb-slide h3 {

        flex: none;
        font: 700 25px/1.2 var(--serif);
        color: var(--text);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;

    }

    .fb .fb-words {

        flex: 1;
        min-height: 0;
        overflow-y: auto;
        scrollbar-width: thin;
        scrollbar-color: rgba(255, 255, 255, .15) transparent;

    }

    .fb .fb-words blockquote {

        font-size: 14.5px;
        line-height: 1.75;
        color: #d6d3c2;
        white-space: pre-line;
        overflow-wrap: anywhere;

    }

    .fb .fb-words blockquote.none {

        color: var(--dim);
        font-style: italic;

    }

    .fb .fb-reply {

        margin-top: 14px;
        padding: 12px 15px;
        border: 1px solid rgba(147, 204, 122, .3);
        border-radius: 16px;
        background: rgba(147, 204, 122, .08);
        font-size: 13px;
        line-height: 1.6;
        overflow-wrap: anywhere;

    }

    .fb .fb-reply .fb-label {

        color: var(--green);
        margin-bottom: 4px;
    
    }

    .fb .fb-meta {
        
        flex: none;
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    
    }

    .fb .fb-meta span {
        
        max-width: 100%;
        padding: 5px 11px;
        border: 1px solid var(--line);
        border-radius: 99px;
        background: var(--glass2);
        font-size: 11px;
        color: var(--dim);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    
    }

    .fb .fb-who {
        
        flex: none;
        display: flex;
        align-items: center;
        gap: 12px;
        padding-top: 16px;
        border-top: 1px solid var(--line);
    
    }

    .fb .fb-av {
        
        flex: none;
        display: grid;
        place-items: center;
        width: 48px;
        height: 48px;
        border-radius: 50%;
        border: 1px solid var(--goldline);
        background: var(--goldsoft);
        color: var(--gold);
        font: 700 22px var(--serif);
    
    }

    .fb .fb-who div {
        
        flex: 1;
    
    }

    .fb .fb-who strong, .fb .fb-who small {
        
        display: block;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    
    }

    .fb .fb-who strong {

        font-size: 14px;
        font-weight: 500;

    }

    .fb .fb-who small {

        margin-top: 2px;
        font-size: 11.5px;
        color: var(--dim);

    }

    .fb .fb-who .fb-btn {

        flex: none;
        height: 40px;
        padding: 0 18px !important;

    }


    .fb .fb-pager {

        display: flex;
        align-items: center;
        justify-content: center;
        gap: 18px;

    }

    .fb .fb-pager .fb-arrow {

        display: grid;
        place-items: center;
        width: 48px;
        height: 48px;
        border: 1px solid var(--line2);
        border-radius: 50%;
        background: var(--glass);
        color: var(--text);
        font: 22px/1 var(--sans);
        cursor: pointer;
        -webkit-backdrop-filter: blur(14px);
        backdrop-filter: blur(14px);
        transition: transform .2s var(--ease), border-color .2s;

    }

    .fb .fb-pager .fb-arrow:hover {

        transform: translateY(-2px);
        border-color: var(--gold);

    }

    .fb .fb-pages {

        display: flex;
        align-items: center;
        justify-content: center;
        gap: 4px;
        min-width: 130px;

    }

    .fb .fb-pages button {

        display: grid;
        place-items: center;
        width: 22px;
        height: 30px;
        border: 0;
        background: none;
        cursor: pointer;

    }

    .fb .fb-pages button::before {

        content: '';
        width: 8px;
        height: 8px;
        border-radius: 99px;
        background: rgba(255, 255, 255, .3);
        transition: width .3s var(--ease), background-color .3s;

    }

    .fb .fb-pages button.on {

        width: 36px;

    }

    .fb .fb-pages button.on::before {

        width: 26px;
        background: var(--gold);

    }

    .fb .fb-count {

        text-align: center;
        font-size: 12px;
        color: var(--dim);

    }

    .fb .fb-blank {

        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 12px;
        height: 100%;
        padding: 30px;
        text-align: center;

    }

    .fb .fb-blank b {

        font: 700 26px var(--serif);

    }

    .fb .fb-blank p {

        max-width: 340px;
        font-size: 13px;
        line-height: 1.6;
        color: var(--dim);

    }

    .fb .fb-none {

        padding: 30px 16px;
        text-align: center;
        font-size: 12.5px;
        color: var(--dim);

    }

    /* modal ng reply */

    .fb .fb-modal {

        position: fixed;
        inset: 0;
        width: min(520px, calc(100vw - 24px));
        max-width: none;
        height: fit-content;
        max-height: calc(100dvh - 24px);
        margin: auto !important;
        overflow-y: auto;
        border: 1px solid var(--line2);
        border-radius: 28px;
        background: rgba(30, 31, 25, .78);
        color: var(--text);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .1), 0 50px 100px -30px #000;
        -webkit-backdrop-filter: blur(34px) saturate(180%);
        backdrop-filter: blur(34px) saturate(180%);

    }

    .fb .fb-modal::backdrop {

        background: rgba(5, 6, 4, .6);
        -webkit-backdrop-filter: blur(8px);
        backdrop-filter: blur(8px);

    }

    .fb .fb-modal[open] {

        animation: fbPop .35s var(--ease);

    }

    @keyframes fbPop {

        from {

            opacity: 0;
            transform: translateY(16px) scale(.97);

        }

    }

    .fb .fb-mhead {

        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 22px 24px 16px;
        border-bottom: 1px solid var(--line);

    }

    .fb .fb-mhead h3 {

        font: 700 24px var(--serif);
        color: var(--text);
        overflow-wrap: anywhere;

    }

    .fb .fb-x {

        flex: none;
        width: 38px;
        height: 38px;
        border: 1px solid var(--line2);
        border-radius: 50%;
        background: var(--glass);
        color: var(--text);
        cursor: pointer;

    }

    .fb .fb-compose {

        display: flex;
        flex-direction: column;
        gap: 14px;
        padding: 20px 24px 24px;
    
    }

    .fb .fb-quick {
        
        display: flex;
        flex-wrap: wrap;
        justify-content: center;
        gap: 8px;
    
    }

    .fb .fb-quick button {
        
        height: 32px;
        padding: 0 14px;
        border: 1px solid var(--line);
        border-radius: 99px;
        background: var(--glass2);
        color: var(--dim);
        font: 500 11.5px var(--sans);
        cursor: pointer;
    
    }

    .fb .fb-quick button:hover {
        
        color: var(--gold);
        border-color: var(--goldline);
    
    }

    /* form() helper */

    .fb .fb-compose form {

        display: flex !important;
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 12px !important;
        width: 100% !important;
        max-width: none !important;
        margin: 0 !important;
        padding: 0 !important;
    
    }

    .fb .fb-compose form > * {
        
        width: 100% !important;
        max-width: none !important;
        margin-left: 0 !important;
        margin-right: 0 !important;
    
    }

    .fb .fb-compose :is(label, .field > span) {
        
        display: block;
        margin: 0 0 7px;
        font-size: 10.5px;
        font-weight: 600;
        letter-spacing: .14em;
        text-transform: uppercase;
        color: var(--dim);
    
    }

    .fb .fb-compose label.field {
        
        margin: 0;
        width: 100%;
    
    }

    .fb .fb-compose :is(select, textarea) {
        
        display: block;
        width: 100% !important;
        padding: 12px 16px !important;
        border: 1px solid var(--line) !important;
        border-radius: 16px !important;
        background: rgba(0, 0, 0, .22) !important;
        color: var(--text) !important;
        font: 13.5px var(--sans) !important;
        letter-spacing: 0;
        text-transform: none;
        color-scheme: dark;
    
    }

    .fb .fb-compose textarea {
        
        min-height: 104px;
        resize: vertical;
        line-height: 1.6;
    
    }

    .fb .fb-compose select.fb-hide {
        
        display: none !important;
    
    }

    .fb .fb-status {
        
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 6px;
        margin-top: 2px;
    
    }

    .fb .fb-status button {
        
        height: 40px;
        border: 1px solid var(--line);
        border-radius: 99px;
        background: var(--glass2);
        color: var(--dim);
        font: 500 12px var(--sans);
        cursor: pointer;
    
    }

    .fb .fb-status button.on {
        
        background: var(--goldsoft);
        border-color: var(--goldline);
        color: var(--gold);
    
    }

    .fb .fb-compose form :is(button:not([type=button]), input[type=submit]) {
        
        display: flex !important;
        align-items: center;
        justify-content: center !important;
        text-align: center !important;
        height: 48px !important;
        border: 1px solid var(--gold) !important;
        border-radius: 99px !important;
        background: var(--gold) !important;
        color: #19150a !important;
        font: 600 13px var(--sans) !important;
        letter-spacing: .04em;
        cursor: pointer;

    }

    /* ── REPORT: bento ── */

    .fb .fb-range {
        
        display: flex !important;
        flex-direction: row !important;
        flex-wrap: wrap;
        align-items: center !important;
        justify-content: center !important;
        gap: 10px !important;
        width: auto !important;
        margin: 0 auto !important;
        padding: 12px 16px !important;
    
    }

    .fb .fb-range span {
        
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 11px;
        letter-spacing: .12em;
        text-transform: uppercase;
        color: var(--dim);
    
    }

    .fb .fb-range input[type=date] {

        width: 160px !important;
        height: 44px;
        padding: 0 14px !important;
        border: 1px solid var(--line) !important;
        border-radius: 99px !important;
        background: rgba(0, 0, 0, .22) !important;
        color: var(--text) !important;
        font: 13px var(--sans) !important;
        color-scheme: dark;
    
    }

    .fb .fb-bento {
        
        display: grid;
        grid-template-columns: repeat(12, minmax(0, 1fr));
        gap: 14px;
    
    }

    .fb .fb-box {
        
        padding: 22px;
        display: flex;
        flex-direction: column;
        gap: 14px;
    
    }

    .fb .b4 {
        
        grid-column: span 4;
    
    }

    .fb .b5 {
        
        grid-column: span 5;
    
    }

    .fb .b3 {
        
        grid-column: span 3;
    
    }

    .fb .b6 {
        
        grid-column: span 6;
    
    }

    .fb .fb-hero {
        
        height: 290px;
        align-items: center;
        text-align: center;
        justify-content: space-between;
    
    }

    .fb .fb-ring {
        
        position: relative;
        width: 172px;
        height: 172px;
        flex: none;
    
    }

    .fb .fb-ring svg {
        
        width: 100%;
        height: 100%;
        transform: rotate(-90deg);
    
    }

    .fb .fb-ring circle {
        
        fill: none;
        stroke-width: 9;
    
    }

    .fb .fb-ring div {

        position: absolute;
        inset: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        font: 700 46px var(--serif);
        color: var(--gold);
        font-variant-numeric: lining-nums;

    }

    .fb .fb-dist {

        height: 290px;
        justify-content: space-between;

    }

    .fb .fb-line {

        display: grid;
        grid-template-columns: 34px minmax(0, 1fr) 34px;
        align-items: center;
        gap: 12px;
        font-size: 12.5px;
        color: var(--dim);

    }

    .fb .fb-track {

        display: block;
        height: 9px;
        border-radius: 99px;
        background: rgba(255, 255, 255, .08);
        overflow: hidden;

    }

    .fb .fb-track i {

        display: block;
        height: 100%;
        border-radius: 99px;
        background: var(--gold);

    }

    .fb .fb-line b {

        text-align: right;
        color: var(--text);
        font-weight: 500;

    }

    .fb .fb-mini {

        display: grid;
        grid-template-rows: repeat(3, minmax(0, 1fr));
        gap: 14px;
        height: 290px;

    }

    .fb .fb-kpi {

        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 4px;
        text-align: center;

    }

    .fb .fb-kpi b {

        font: 700 28px/1 var(--serif);
        font-variant-numeric: lining-nums;

    }

    .fb .fb-kpi b.bad {

        color: var(--red);

    }

    .fb .fb-scroll {

        height: 300px;

    }

    .fb .fb-title {

        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;

    }

    .fb .fb-title h3 {

        font: 700 22px var(--serif);
        color: var(--text);

    }

    .fb .fb-rows {

        flex: 1;
        min-height: 0;
        overflow-y: auto;
        scrollbar-width: thin;
        scrollbar-color: rgba(255, 255, 255, .15) transparent;

    }

    .fb .fb-row {

        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 13px 14px;
        margin-bottom: 8px;
        border: 1px solid var(--line);
        border-radius: 16px;
        background: var(--glass2);

    }

    .fb .fb-row > div {

        flex: 1;

    }

    .fb .fb-row strong {

        display: block;
        font-size: 13.5px;
        font-weight: 500;
        overflow-wrap: anywhere;

    }

    .fb .fb-row small {

        display: block;
        margin-top: 2px;
        font-size: 11.5px;
        color: var(--dim);

    }

    .fb .fb-row em {

        font: 700 22px var(--serif);
        font-style: normal;
        font-variant-numeric: lining-nums;
        color: var(--gold);

    }


    @media (max-width: 980px) {

        .fb .fb-stage {
            
            --step1: 150px;
            --step2: 250px;
        
        }

        .fb .b3, .fb .b4, .fb .b5, .fb .b6 {
            grid-column: 1 / -1;
        }

        .fb .fb-mini {

            height: auto;
            grid-template-rows: none;

        }

        .fb .fb-kpi {

            height: 86px;

        }

    }

    @media (max-width: 700px) {

        .fb .fb-stage {

            height: 500px;
            --step1: 40px;
            --step2: 40px;

        }

        .fb .fb-slide {

            width: calc(100% - 48px);
            height: 470px;
            margin-left: 0 !important;
            left: 24px;
            padding: 22px 20px 18px;

        }

        .fb .fb-slide:is([data-pos="-2"], [data-pos="2"]) {

            opacity: 0;
            pointer-events: none;
        }


        .fb .fb-who {

            flex-wrap: wrap;

        }

    }

    @media (max-width: 560px) {

        .fb .fb-head h2 {

            font-size: 30px;

        }


        .fb .fb-search {

            width: 100% !important;

        }

    }

    @media (prefers-reduced-motion: reduce) {

        .fb * {

            animation: none !important;
            transition: none !important;
        }

    }

    /* ── mas malapad na card (parehong taas) ── */

    @media (min-width: 981px) {

        .fb .fb-stage {

            --step1: 235px;
            --step2: 350px;
        }

        .fb .fb-slide {

            width: 560px;
            margin-left: -280px !important;
            padding: 28px 36px 22px;

        }

    }

    @media (min-width: 701px) and (max-width: 980px) {

        .fb .fb-slide {

            width: 500px;
            margin-left: -250px !important;

        }

        .fb .fb-stage {

            --step1: 110px;
            --step2: 190px;

        }

    }

    /* ── footer ng modal: Cancel at Save ── */

    .fb .fb-compose .fb-foot {

        display: grid !important;
        grid-template-columns: minmax(0, 1fr) minmax(0, 2fr);
        gap: 10px;
        width: 100% !important;
        margin: 4px 0 0 !important;
        padding: 16px 0 0 !important;
        border-top: 1px solid var(--line);

    }

    .fb .fb-compose .fb-foot button {

        position: static !important;
        float: none !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        align-self: stretch !important;
        width: 100% !important;
        min-width: 0 !important;
        max-width: none !important;
        height: 48px !important;
        min-height: 48px !important;
        margin: 0 !important;
        padding: 0 16px !important;
        border-radius: 99px !important;
        background-image: none !important;
        box-shadow: none !important;
        font: 600 13px/1 var(--sans) !important;
        letter-spacing: .04em !important;
        text-transform: none !important;
        text-align: center !important;
        cursor: pointer;

    }

    .fb .fb-compose .fb-foot .fb-cancel {

        border: 1px solid var(--line2) !important;
        background-color: var(--glass) !important;
        color: var(--text) !important;

    }

    .fb .fb-compose .fb-foot .fb-save {
        border: 1px solid var(--gold) !important;
        background-color: var(--gold) !important;
        color: #19150a !important;
    }

    .fb .fb-compose .fb-foot button:hover {
        filter: brightness(1.08);
    }


    @media print {

        #sidebar, .topbar, .fb-deco, .fb .fb-bar, .fb .fb-range {
            
            display: none !important;
        
        }

        body, #mainContent {
            
            background: #fff !important;
            margin: 0 !important;
        
        }

        .fb {
            
            width: 100% !important;
            margin: 0 !important;
            min-height: 0 !important;
            --text: #111;
            --dim: #555;
            --gold: #7a5f1c;
            --line: #ccc;
            --line2: #ccc;
        
        }

        .fb .fb-glass {
            
            box-shadow: none;
            background: #fff;
            -webkit-backdrop-filter: none;
            backdrop-filter: none;
            break-inside: avoid;
        
        }

        .fb .fb-scroll {
            
            height: auto;
        
        }

        .fb .fb-track i {
            
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        
        }

    }

</style>

<div class="fb">

    <div class="fb-deco" aria-hidden="true"><i></i><i></i><i></i></div>

    <header class="fb-head">
        <div>
            <h2>Customer Feedback</h2>
            <p>Read what guests say, reply to them, and track satisfaction.</p>
        </div>
        <div class="fb-bar">
            <nav class="fb-seg">
                <a href="?tab=inbox" class="<?= $tab === 'inbox' ? 'on' : '' ?>">Feedback inbox</a>
                <a href="?tab=reports" class="<?= $tab === 'reports' ? 'on' : '' ?>">Satisfaction report</a>
            </nav>
            <a class="fb-btn" href="customer-feedback.php" target="_blank" rel="noopener">Open feedback form ↗</a>
            <button type="button" class="fb-btn" data-copy>Copy form link</button>
        </div>
    </header>

<?php if ($tab === 'inbox'): ?>

    <section class="fb-deck">

        <div class="fb-tools">
            <input type="search" class="fb-search" placeholder="Search name, message, or code" aria-label="Search feedback">
            <nav class="fb-filters">
                <?php foreach ($filters as $key => $label): ?>
                    <a href="?tab=inbox&amp;show=<?= e($key) ?>" class="<?= $f === $key ? 'on' : '' ?>"><?= e($label) ?> <b><?= $counts[$key] ?? 0 ?></b></a>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="fb-stage<?= $list ? '' : ' fb-glass' ?>" aria-live="polite">

            <?php if (!$list): ?>
                <div class="fb-blank">
                    <span class="fb-av">★</span>
                    <b>No feedback here</b>
                    <p>Share the customer form link or print it as a QR code.</p>
                </div>
            <?php else: ?>
                <div class="fb-blank" data-nomatch hidden><b>No match</b><p>Try another name, word, or reference code.</p></div>
            <?php endif; ?>

            <?php foreach ($list as $r):
                $name = $r['customer_name'] ?: 'Anonymous customer';
                $canReply = $ME['manager'] && isset(my_branches()[$r['branch']]);
                $statusChip = $chip($STATUS[$r['status']] ?? $r['status'], $r['status'] === 'new' ? 'warn' : 'good');
            ?>
                <article class="fb-slide" hidden data-id="<?= (int)$r['id'] ?>"
                    data-mark="<?= $r['is_complaint'] && $r['status'] !== 'resolved' ? 'bad' : ($r['status'] === 'new' ? 'new' : '') ?>"
                    data-find="<?= e(mb_strtolower($name . ' ' . $r['message'] . ' ' . $r['ref_code'] . ' ' . $r['product_name'] . ' ' . $branchName($r['branch']))) ?>">

                    <div class="fb-top">
                        <?= str_replace('"fb-stars"', '"fb-stars big"', $stars($r['rating'])) ?>
                        <span class="fb-tags"><?= $statusChip ?> <?= $r['is_complaint'] ? $chip('Complaint', 'bad') : '' ?></span>
                    </div>
                    <h3><?= e($r['product_name'] ?: 'Overall experience') ?></h3>
                    <div class="fb-words">
                        <blockquote class="<?= $r['message'] ? '' : 'none' ?>"><?= e($r['message'] ?: 'No written message, rating only.') ?></blockquote>
                        <?php if ($r['response']): ?>
                            <div class="fb-reply"><span class="fb-label">Reply by <?= e($r['responded_by']) ?></span><?= e($r['response']) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="fb-meta">
                        <?php if ($r['service_rating']): ?><span>Service <?= (int)$r['service_rating'] ?>/5</span><?php endif; ?>
                        <?php if ($r['product_rating']): ?><span>Product <?= (int)$r['product_rating'] ?>/5</span><?php endif; ?>
                        <span><?= e($r['ref_code']) ?></span>
                        <?php if ($ME['manager'] && $r['contact']): ?><span><?= e($r['contact']) ?></span><?php endif; ?>
                    </div>
                    <div class="fb-who">
                        <span class="fb-av"><?= e(mb_strtoupper(mb_substr(trim($name), 0, 1))) ?></span>
                        <div>
                            <strong><?= e($name) ?></strong>
                            <small><?= e($branchName($r['branch']) . ' · ' . dt($r['created_at'])) ?></small>
                        </div>
                        <?php if ($canReply): ?>
                            <button type="button" class="fb-btn gold" data-reply><?= $r['response'] ? 'Edit reply' : 'Respond' ?></button>
                        <?php endif; ?>
                    </div>

                    <?php if ($canReply): ?>
                        <dialog class="fb-modal" aria-label="Reply to <?= e($name) ?>">
                            <div class="fb-mhead">
                                <div><span class="fb-label">Review and respond</span><h3><?= e($name) ?></h3></div>
                                <button type="button" class="fb-x" data-x aria-label="Close">✕</button>
                            </div>
                            <div class="fb-compose">
                                <div class="fb-quick">
                                    <button type="button" data-text="Thank you for your kind words! We look forward to serving you again.">Thank you</button>
                                    <button type="button" data-text="We are sorry for your experience. We are looking into this and will make it right.">Apology</button>
                                    <button type="button" data-text="This has been resolved. Thank you for helping us improve.">Resolved</button>
                                </div>
                                <?= form('respond', select('Status', 'status', $STATUS, $r['status'] === 'new' ? 'reviewed' : $r['status']) . field('Reply (customer sees this using the reference code)', 'response', 'textarea', 'maxlength="2000"', $r['response']), 'Save', ['id' => $r['id']]) ?>
                            </div>
                        </dialog>
                    <?php endif; ?>

                </article>
            <?php endforeach; ?>
        </div>

        <?php if ($list): ?>
            <div class="fb-pager">
                <button type="button" class="fb-arrow" data-step="-1" aria-label="Previous feedback">‹</button>
                <div class="fb-pages"></div>
                <button type="button" class="fb-arrow" data-step="1" aria-label="Next feedback">›</button>
            </div>
            <p class="fb-count"></p>
        <?php endif; ?>

    </section>

<?php else: ?>

    <form class="fb-range fb-glass" method="get">
        <input type="hidden" name="tab" value="reports">
        <span>From <input type="date" name="from" value="<?= e($from) ?>"></span>
        <span>To <input type="date" name="to" value="<?= e($to) ?>"></span>
        <button class="fb-btn gold">View</button>
        <button type="button" class="fb-btn" onclick="window.print()">Print</button>
        <button type="button" class="fb-btn" data-csv="feedback-report-<?= e($from . '-to-' . $to) ?>.csv">Export CSV</button>
    </form>

    <section class="fb-bento">

        <div class="fb-box fb-glass fb-hero b4">
            <span class="fb-label">Satisfied guests (4–5★)</span>
            <div class="fb-ring">
                <svg viewBox="0 0 120 120" aria-hidden="true">
                    <circle cx="60" cy="60" r="52" stroke="rgba(255,255,255,.09)"/>
                    <?php if ($happy): ?><circle cx="60" cy="60" r="52" stroke="#d4b46a" stroke-linecap="round" pathLength="100" stroke-dasharray="<?= $happy ?> 100"/><?php endif; ?>
                </svg>
                <div><?= $n ? $happy . '%' : '—' ?></div>
            </div>
            <span class="fb-label"><?= $n ?> response<?= $n === 1 ? '' : 's' ?></span>
        </div>

        <div class="fb-box fb-glass fb-dist b5">
            <span class="fb-label">Rating breakdown</span>
            <?php foreach ($dist as $star => $count): ?>
                <div class="fb-line"><span><?= $star ?> ★</span><span class="fb-track"><i style="width:<?= $n ? round($count / $n * 100, 1) : 0 ?>%"></i></span><b><?= $count ?></b></div>
            <?php endforeach; ?>
        </div>

        <div class="fb-mini b3">
            <div class="fb-glass fb-kpi"><span class="fb-label">Overall</span><b><?= $avg($s['overall']) ?></b></div>
            <div class="fb-glass fb-kpi"><span class="fb-label">Service · Products</span><b><?= $avg($s['service']) ?> · <?= $avg($s['product']) ?></b></div>
            <div class="fb-glass fb-kpi"><span class="fb-label">Complaints (unresolved)</span><b class="<?= (int)$s['open_c'] ? 'bad' : '' ?>"><?= (int)$s['complaints'] ?> (<?= (int)$s['open_c'] ?>)</b></div>
        </div>

        <div class="fb-box fb-glass fb-scroll b6">
            <div class="fb-title"><h3>By branch</h3></div>
            <div class="fb-rows">
                <?php foreach ($byBranch as $b): ?>
                    <div class="fb-row" data-row="<?= e(json_encode(['Branch', $branchName($b['branch']), (int)$b['n'], $avg($b['a']), $avg($b['sv']), (int)$b['c']])) ?>">
                        <div><strong><?= e($branchName($b['branch'])) ?></strong><small><?= (int)$b['n'] ?> responses · Service <?= $avg($b['sv']) ?> · <?= (int)$b['c'] ?> complaints</small></div>
                        <em><?= $avg($b['a']) ?></em>
                    </div>
                <?php endforeach; ?>
                <?php if (!$byBranch): ?><div class="fb-none">No feedback in this period.</div><?php endif; ?>
            </div>
        </div>

        <div class="fb-box fb-glass fb-scroll b6">
            <div class="fb-title"><h3>Products</h3><span class="fb-label">Lowest rated first</span></div>
            <div class="fb-rows">
                <?php foreach ($products as $x): $low = $x['a'] < 3.5; ?>
                    <div class="fb-row" data-row="<?= e(json_encode(['Product', (string)$x['product_name'], (int)$x['n'], $avg($x['a']), '', ''])) ?>">
                        <div><strong><?= e($x['product_name']) ?></strong><small><?= (int)$x['n'] ?> reviews</small></div>
                        <?= $chip($low ? 'Needs improvement' : 'Doing well', $low ? 'bad' : 'good') ?>
                        <em><?= $avg($x['a']) ?></em>
                    </div>
                <?php endforeach; ?>
                <?php if (!$products): ?><div class="fb-none">No product reviews in this period.</div><?php endif; ?>
            </div>
        </div>

    </section>

<?php endif; ?>

</div>

<script>

(function () {

    const page = document.querySelector('.fb');

    // Gitnang-gitna sa tabi ng sidebar, pahalang at patayo
    const set = (prop, value) => page.style.setProperty(prop, value, 'important');
    
    function center() {
        
        const side = document.getElementById('sidebar')?.getBoundingClientRect();
        const bar = document.querySelector('.topbar')?.getBoundingClientRect();
        const left = side && side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
        const right = document.documentElement.clientWidth;
        
        set('width', Math.min(1120, right - left - (right - left > 700 ? 48 : 24)) + 'px');
        set('max-width', 'none');
        set('margin-left', '0px');
        set('margin-right', '0px');
        
        const r = page.getBoundingClientRect();
        
        set('margin-left', (left + right - r.left - r.right) / 2 + 'px');
        
        const top = page.getBoundingClientRect().top + scrollY;
        const gap = Math.max(0, top - (bar ? bar.bottom + scrollY : 0));
        
        set('min-height', Math.max(0, innerHeight - top - gap) + 'px');
    
    }

    center();
    
    addEventListener('resize', center);
    addEventListener('load', center);
    
    const sidebar = document.getElementById('sidebar');
    
    if (sidebar) 
        
        new ResizeObserver(center).observe(sidebar);

    // Kopyahin ang link ng form
    const copy = page.querySelector('[data-copy]');
    
    copy.addEventListener('click', () => {
        
        const url = new URL('customer-feedback.php', location.href).href;
        
        const done = () => { 
            
            copy.textContent = 'Link copied ✓'; 
            
            setTimeout(() => copy.textContent = 'Copy form link', 1800); 
        
        };

        const manual = () => prompt('Copy this link:', url);
        
        navigator.clipboard ? navigator.clipboard.writeText(url).then(done, manual) : manual();
    }
    
    );

    // Export CSV
    page.querySelector('[data-csv]')?.addEventListener('click', e => {
        
        const cell = v => { 
            
            v = String(v); 
            
            if (/^[=+\-@\t\r]/.test(v)) v = "'" + v; 
            
            return '"' + v.replace(/"/g, '""') + '"'; 
        
        };

        const rows = [['Type', 'Name', 'Responses', 'Overall', 'Service', 'Complaints'], ...[...page.querySelectorAll('[data-row]')].map(r => JSON.parse(r.dataset.row))];
        const a = document.createElement('a');
        
        a.href = URL.createObjectURL(new Blob(['\ufeff' + rows.map(r => r.map(cell).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8' }));
        a.download = e.currentTarget.dataset.csv;
        
        a.click();
        
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    
    }

    );

    // Inbox: isa-isang feedback
    
    const deck = page.querySelector('.fb-deck');
    
    if (!deck) 
        
        return;
    
    const slides = [...deck.querySelectorAll('.fb-slide')];
    
    let found = slides.slice(), now = 0;

    function show(index, dir) {

        now = found.length ? (index + found.length) % found.length : 0;
        
        const n = found.length;
        
        slides.forEach(sl => {
            
            const i = found.indexOf(sl);
            let pos = i - now;                       // paikot: pinakamalapit na distansya
            
            if (pos > n / 2) 
                
                pos -= n;
            
            if (pos < -n / 2) 
                
                pos += n;
            
            sl.hidden = i < 0 || Math.abs(pos) > 2;
            sl.dataset.pos = pos;
            sl.inert = false;
            
            [...sl.children].forEach(c => { if (c.tagName !== 'DIALOG') c.inert = pos !== 0; });
        
        }
    
        );

        const none = deck.querySelector('[data-nomatch]');
        
        if (none) 
            
            none.hidden = found.length > 0;
        
        const pages = deck.querySelector('.fb-pages');
        
        if (!pages) 
            
            return;
        
        const first = Math.max(0, Math.min(now - 2, found.length - 5));
        
        pages.replaceChildren(...found.slice(first, first + 5).map((sl, i) => {
            
            const b = document.createElement('button');
            
            b.type = 'button';
            b.setAttribute('aria-label', 'Feedback ' + (first + i + 1));
            
            if (first + i === now) { 
                
                b.className = 'on'; b.setAttribute('aria-current', 'true'); 
            
            }

            b.addEventListener('click', () => show(first + i, first + i >= now ? 1 : -1));
            
            return b;
        
        }
    
        )
    
        );

        deck.querySelector('.fb-count').textContent = found.length ? (now + 1) + ' of ' + found.length : '0 of 0';
        
        if (found[now]) 
            
            try { 
                
                sessionStorage.setItem('fbOpen', found[now].dataset.id); 
            
            } catch (x) {}
    
    }

    let last = null;

    try { 
        
        last = sessionStorage.getItem('fbOpen'); 
    
    } catch (x) {}
    
    if (slides.length) 
        
        show(Math.max(0, slides.findIndex(sl => sl.dataset.id === last)), 1);

    deck.querySelectorAll('[data-step]').forEach(b => b.addEventListener('click', () => show(now + +b.dataset.step, +b.dataset.step)));
    
    document.addEventListener('keydown', e => {
        
        if (deck.querySelector('dialog[open]') || e.target.closest('input,textarea,select') || !found.length) 
        
            return;
        
        if (e.key === 'ArrowLeft') 
            
            show(now - 1, -1);

        if (e.key === 'ArrowRight') 
            
            show(now + 1, 1);
    
    }

    );

    const search = deck.querySelector('.fb-search');
    
    search.addEventListener('input', () => {
        
        const q = search.value.trim().toLowerCase();
        
        found = slides.filter(sl => sl.dataset.find.includes(q));
        
        if (slides.length) 
            
            show(0, 1);

    }

    );

    // Pindutin ang card sa likod para ilapit; swipe sa phone
    slides.forEach(sl => sl.addEventListener('click', () => {

        const pos = +sl.dataset.pos;
        
        if (pos) 
            
            show(now + pos, Math.sign(pos));
    
    }

    )

    );

    const stage = deck.querySelector('.fb-stage');
    
    let touchX = null;
    
    stage.addEventListener('touchstart', e => touchX = e.touches[0].clientX, { passive: true });
    
    stage.addEventListener('touchend', e => {
        
        if (touchX === null || deck.querySelector('dialog[open]')) 
            
            return;

        const dx = e.changedTouches[0].clientX - touchX;
        
        if (Math.abs(dx) > 50) 
            
            show(now + (dx < 0 ? 1 : -1), 1);
        
        touchX = null;
    
    }

    );

    // Modal
    deck.querySelectorAll('[data-reply]').forEach(b => b.addEventListener('click', e => { 
        
        e.stopPropagation(); 
        b.closest('.fb-slide').querySelector('dialog').showModal(); 
    
    }

    )

    );

    deck.querySelectorAll('dialog').forEach(d => {
        
        let outside = false;
        
        d.querySelector('[data-x]').addEventListener('click', () => d.close());
        d.addEventListener('pointerdown', e => outside = e.target === d);
        
        d.addEventListener('click', e => { 
            
            if (outside && e.target === d) 
                
                d.close(); 
            
        }
    
        );

    }

    );

    // Ilipat ang Save sa sariling footer katabi ng Cancel
    deck.querySelectorAll('.fb-modal').forEach(d => {

        const form = d.querySelector('form');
        const save = form?.querySelector('button:not([type=button]),input[type=submit]');
        
        if (!save) 
            
            return;
        
        const foot = document.createElement('div');
        const cancel = document.createElement('button');
        
        foot.className = 'fb-foot';
        
        cancel.type = 'button';
        cancel.className = 'fb-cancel';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', () => d.close());
        
        const wrap = save.parentElement;
        
        save.classList.add('fb-save');
        
        foot.append(cancel, save);
        form.append(foot);
        
        if (wrap !== form && !wrap.querySelector('input,select,textarea,button')) 
            
            wrap.remove();

    }

    );

    // Status bilang tatlong button, at quick replies
    deck.querySelectorAll('.fb-compose').forEach(box => {

        const sel = box.querySelector('select[name="status"]');
        
        if (sel) {
            
            const group = document.createElement('div');
            
            group.className = 'fb-status';
            
            [...sel.options].forEach(o => {
                
                const b = document.createElement('button');
                
                b.type = 'button';
                b.textContent = o.text;
                b.className = o.value === sel.value ? 'on' : '';
                
                b.addEventListener('click', () => {
                    
                    sel.value = o.value;
                    [...group.children].forEach(c => c.classList.toggle('on', c === b));
                
                }
            
                );

                group.appendChild(b);
            
            }
        
            );

            sel.classList.add('fb-hide');
            sel.after(group);
        
        }

        box.querySelectorAll('[data-text]').forEach(b => b.addEventListener('click', () => {

            const t = box.querySelector('textarea[name="response"]');
            
            if (!t || (t.value.trim() && t.value !== b.dataset.text && !confirm('Replace the reply you already typed?'))) 
                
                return;

            t.value = b.dataset.text;
            t.focus();

        }
    
        )
    
        );

    }

    );

}

)

();

</script>
<?php

    layout_end();