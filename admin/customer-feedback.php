<?php

    /* Public page for those customers (walang admin login). */
    define('FEAT_PUBLIC', true);
    require_once __DIR__ . '/feat-core.php';

    $STARS = [
        
        '' => '— Select —', 
        5 => '★★★★★ Excellent', 
        4 => '★★★★ Good', 
        3 => '★★★ Okay', 
        2 => '★★ Poor', 
        1 => '★ Very poor'
        
    ];

    $products = ['' => '— None —'];

    try { 
        
    foreach (all('SELECT name FROM products ORDER BY name') as $r) 
        
        $products[$r['name']] = $r['name']; 
        
    } catch (Throwable $e) {}

    handle( [

        'feedback' => function () use ($products) {
            
            if (($_POST['website'] ?? '') !== '') 
                
                throw new UserError('Submission rejected.'); // honeypot
            
            if (time() - ($_SESSION['ft_last_feedback'] ?? 0) < 60) 
                
                throw new UserError('Please wait a minute before sending another one.');
            
            $rate = function (string $k, bool $req = false): ?int {
                
                $v = (int)($_POST[$k] ?? 0);
                
                if ($v >= 1 && $v <= 5) 
                    
                    return $v;
                
                if ($req) 
                    
                    throw new UserError('Please rate your overall experience.');
                
                return null;
            
            };
            
            $branch = in_choice('branch', BRANCHES);
            $product = (string)($_POST['product'] ?? '');

            if ($product !== '' && !isset($products[$product])) 
                
                $product = '';
            
            $complaint = empty($_POST['complaint']) ? 0 : 1;
            $message = in_str('message', 2000, (bool)$complaint);
            $ref = 'FB-' . strtoupper(bin2hex(random_bytes(5)));
            
            insert('ft_feedback', [
                
                'ref_code' => $ref, 
                'branch' => $branch, 
                'customer_name' => in_str('name', 100, false), 
                'contact' => in_str('contact', 120, false),
                'rating' => $rate('rating', true), 
                'service_rating' => $rate('service_rating'), 
                'product_name' => $product, 
                'product_rating' => $product ? $rate('product_rating') : null,
                'is_complaint' => $complaint, 
                'message' => $message]);
            
            $_SESSION['ft_last_feedback'] = time();
            
            return "Thank you! Your reference code is $ref. Keep it to check our reply.";
        
        },
    
    ]
    
    );

    $flash = $_SESSION['ft_flash'] ?? null; unset($_SESSION['ft_flash']);
    $ref = is_string($_GET['ref'] ?? null) ? strtoupper(trim($_GET['ref'])) : '';
    $found = $ref ? one('SELECT * FROM ft_feedback WHERE ref_code = ?', [$ref]) : null;

?>

<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Share your feedback — SIPPERÉ Café</title><?php ft_styles(); ?>
<style>

    .public {
        
        max-width:680px;
        margin:0 auto
        
    }
    
    .public header {
        
        text-align:center;
        padding:14px 0
        
    }
    
    .hp {
        
        position:absolute;
        left:-9999px
        
    }
    
</style>
</head>

<body>

<main class="page public">

  <header><div class="sb-sub">SIPPERÉ Café</div><h1>Tell us about your visit</h1></header>

  <?php if ($flash): ?>
    
    <div class="flash <?= e($flash[0]) ?>" role="status"><?= e($flash[1]) ?></div>
    
  <?php endif; ?>

  <?php

    panel('Your feedback', form('feedback',
        select('Branch', 'branch', BRANCHES) . select('Overall experience', 'rating', $STARS) . select('Service of our staff', 'service_rating', $STARS, '', '')
        . select('Product you had', 'product', $products, '', '') . select('Product quality and presentation', 'product_rating', $STARS, '', '')
        . field('Your name (optional)', 'name', 'text', 'maxlength="100"') . field('Email or phone (optional)', 'contact', 'text', 'maxlength="120"')
        . field('Comments', 'message', 'textarea', 'maxlength="2000"')
        . '<label class="check wide"><input type="checkbox" name="complaint" value="1">This is a complaint (please describe it above)</label>'
        . '<label class="hp" aria-hidden="true">Leave blank<input name="website" tabindex="-1" autocomplete="off"></label>', 'Send feedback'), true);

  ?>

  <details class="panel" <?= $ref ? 'open' : '' ?>><summary>Check our reply</summary><div class="panel-body">

    <form method="get" class="row"><?= field('Reference code', 'ref', 'text', 'required maxlength="20"', $ref) ?><button class="btn">Check</button></form>

    <?php if ($ref && !$found): ?><p>No feedback found with that code.</p>

    <?php elseif ($found): ?><p style="margin-top:14px"><?= $found['response'] ? '<span class="body-text">' . e($found['response']) . '</span>' : 'We have received your feedback. No reply yet.' ?></p><?php endif; ?>

  </div>

  </details>

</main>

<script>

    document.addEventListener('submit',function(e) {
        
        setTimeout(function() {
            
            e.target.querySelectorAll('button').forEach(function(b){b.disabled=true})
            
        },
        
        0)
        
    }
    
    )
    
</script>

</body>

</html>