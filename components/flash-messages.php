<?php
/**
 * Shared Flash Message Component
 * Checks for session flash messages across standard channels ('success', 'error', 'warning', 'info')
 * and renders dismissible alert banners.
 */
declare(strict_types=1);

require_once __DIR__ . '/../utils/session.php';
require_once __DIR__ . '/../utils/sanitize.php';

$flash_types = [
    'success' => ['class' => 'alert-success', 'icon' => 'check_circle'],
    'error'   => ['class' => 'alert-error',   'icon' => 'error'],
    'warning' => ['class' => 'alert-warning', 'icon' => 'warning'],
    'info'    => ['class' => 'alert-info',    'icon' => 'info'],
];

foreach ($flash_types as $type => $meta):
    $msg = get_flash($type);
    if ($msg):
?>

<?php
// Auto-hide time in milliseconds (5000 = 5s, 6000 = 6s, 10000 = 10s)
$duration = (int)($meta['duration'] ?? 6000);
$uid      = 'flash_' . uniqid();
?>

<?php if (empty($GLOBALS['flash_css_printed'])): $GLOBALS['flash_css_printed'] = true; ?>
<style>
    /* Fixed corner stack. If you show several messages, keep ONE .flash-stack
       outside your loop and put only the .flash-toast parts inside it. */
    .flash-stack {
        position: fixed;
        top: 20px;
        left: 50%;
        transform: translateX(-50%);
        z-index: 9999;
        display: flex;
        flex-direction: column;
        gap: 12px;
        width: min(500px, calc(100vw - 40px));
        pointer-events: none;
    }

    .flash-toggle { display: none; }
    .flash-toggle:checked + .flash-toast { display: none; }

    .flash-toast {
        --flash-delay: 6000ms;
        pointer-events: auto;
        position: relative;
        overflow: hidden;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 14px 16px;
        border-radius: 14px;
        text-align: left;
        box-shadow: 0 10px 30px rgba(0, 0, 0, .18), 0 2px 6px rgba(0, 0, 0, .08);
        backdrop-filter: blur(8px);
        cursor: default;

        /* 1) pop in with a bounce  2) fade/slide out after the delay */
        animation:
            flash-pop .55s cubic-bezier(.34, 1.56, .64, 1) both,
            flash-out .5s ease-in forwards;
        animation-delay: 0s, var(--flash-delay);
        transition: transform .25s ease, box-shadow .25s ease;
    }

    /* hover: lift up and PAUSE the auto-hide timer */
    .flash-toast:hover {
        transform: translateY(-3px) scale(1.02);
        box-shadow: 0 16px 40px rgba(0, 0, 0, .25), 0 4px 10px rgba(0, 0, 0, .1);
        animation-play-state: paused;
    }
    .flash-toast:hover .flash-bar { animation-play-state: paused; }

    .flash-body {
        display: flex;
        align-items: center;
        gap: 10px;
        font-weight: 500;
        line-height: 1.4;
    }

    /* icon wobbles once, right after the pop */
    .flash-icon {
        animation: flash-wiggle .7s .35s ease both;
        transform-origin: center;
    }

    /* close button (CSS-only via label + hidden checkbox) */
    .flash-close {
        flex-shrink: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 5px;
        border-radius: 50%;
        cursor: pointer;
        opacity: .6;
        transition: opacity .2s, background .2s, transform .3s;
    }
    .flash-close:hover {
        opacity: 1;
        background: rgba(0, 0, 0, .1);
        transform: rotate(90deg) scale(1.1);
    }
    .flash-close:active { transform: rotate(90deg) scale(.9); }

    /* countdown bar */
    .flash-bar {
        position: absolute;
        left: 0;
        bottom: 0;
        width: 100%;
        height: 4px;
        background: currentColor;
        opacity: .35;
        transform-origin: left;
        animation: flash-shrink var(--flash-delay) linear forwards;
    }

    @keyframes flash-pop {
        0%   { opacity: 0; transform: translateY(-60px) scale(.7); }
        100% { opacity: 1; transform: translateY(0) scale(1); }
    }
    @keyframes flash-out {
        0%   { opacity: 1; transform: translateY(0) scale(1); max-height: 120px; }
        70%  { opacity: 0; transform: translateY(-50px) scale(.9); max-height: 120px; }
        100% { opacity: 0; transform: translateY(-50px) scale(.9); max-height: 0;
               padding-top: 0; padding-bottom: 0; margin: 0;
               visibility: hidden; pointer-events: none; }
    }
    @keyframes flash-wiggle {
        0%, 100% { transform: rotate(0); }
        20% { transform: rotate(-18deg) scale(1.2); }
        40% { transform: rotate(14deg) scale(1.2); }
        60% { transform: rotate(-8deg); }
        80% { transform: rotate(4deg); }
    }
    @keyframes flash-shrink {
        from { transform: scaleX(1); }
        to   { transform: scaleX(0); }
    }

    @media (prefers-reduced-motion: reduce) {
        .flash-toast, .flash-icon { animation-duration: .01ms !important; }
        .flash-toast:hover { transform: none; }
    }
</style>
<?php endif; ?>

<div class="flash-stack">
    <input type="checkbox" id="<?= $uid ?>" class="flash-toggle">

    <div class="alert flash-toast <?= $meta['class'] ?>"
         style="--flash-delay: <?= $duration ?>ms;"
         role="alert" aria-live="polite">

        <div class="flash-body">
            <span class="material-symbols-outlined icon-sm flash-icon" aria-hidden="true"><?= $meta['icon'] ?></span>
            <span><?= e($msg) ?></span>
        </div>

        <label for="<?= $uid ?>" class="flash-close" role="button" aria-label="Dismiss alert">
            <span class="material-symbols-outlined icon-xs">close</span>
        </label>

        <div class="flash-bar" style="animation-duration: <?= $duration ?>ms;"></div>
    </div>
</div>
<?php
    endif;
endforeach;
?>
