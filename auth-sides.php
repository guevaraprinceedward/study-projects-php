<?php
    /* Artwork + mga slide sa tabi ng sign in / register */
    $isReg = basename($_SERVER['SCRIPT_NAME']) === 'register.php';

    $cup   = '<path d="M18 8h1a4 4 0 0 1 0 8h-1M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8zM6 1v3M10 1v3M14 1v3"/>';
    $pin   = '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>';
    $bean  = '<ellipse cx="12" cy="12" rx="7" ry="10" transform="rotate(30 12 12)"/><path d="M15.5 4C9 9 15 14 8.5 20"/>';
    $user  = '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>';
    $bag   = '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4zM3 6h18M16 10a4 4 0 0 1-8 0"/>';

    $slides = $isReg
        ? [ [$user, 'Create your account', 'A username and a password is all it takes.'],
            [$pin,  'Choose your branch',  'Order from Laguna or Manila, each with its own menu.'],
            [$bag,  'Place your order',    'Drinks are pulled fresh the moment you order.'] ]
        : [ [$cup,  'Made to order',       'Every shot is pulled when you ask for it. Nothing waits on a shelf.'],
            [$pin,  'Two branches',        'Laguna and Manila, the same standard in both.'],
            [$bean, 'From bean to cup',    'Beans chosen with intent, roasted in small batches.'] ];
?>
<aside class="show-side">

    <div class="scene">
        <?php if ($isReg): ?>
            <img src="auth-table.webp" width="1100" height="1300" alt="A latte, coffee beans, milk and a golden spoon on black marble">
            <svg class="steam" viewBox="0 0 1100 1300" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
                <path d="M520 520C470 460 575 420 520 350S550 260 530 200"/>
                <path d="M590 530C645 460 535 405 600 330S560 240 600 170"/>
                <path d="M660 515C625 455 715 415 665 345S700 270 675 220"/>
            </svg>
        <?php else: ?>
            <img src="auth-pour.webp" width="1100" height="1300" alt="Espresso pouring from a portafilter into a SIPPERÉ cup">
            <svg viewBox="0 0 1100 1300" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
                <g class="flow"><path d="M508 550C504 610 520 640 524 690L529 798"/><path d="M590 550C594 610 578 640 575 690L569 798"/></g>
                <g class="steam">
                    <path d="M455 780C405 720 510 680 455 610S485 520 465 460"/>
                    <path d="M630 780C685 710 575 655 640 580S600 490 640 420"/>
                </g>
            </svg>
        <?php endif; ?>
    </div>

    <div class="chips">
        <span class="glass"><i></i>Laguna &middot; Manila</span>
    </div>

    <div class="story glass">
        <div class="slides">
            <?php foreach ($slides as $i => $s): ?>
            <div class="slide <?= $i === 0 ? 'on' : '' ?>">
                <b><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><?= $s[0] ?></svg></b>
                <div><h2><?= $s[1] ?></h2><p><?= $s[2] ?></p></div>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="bars">
            <?php foreach ($slides as $i => $s): ?>
            <button type="button" class="<?= $i === 0 ? 'on' : '' ?>" aria-label="Slide <?= $i + 1 ?>"></button>
            <?php endforeach; ?>
        </div>
    </div>

</aside>