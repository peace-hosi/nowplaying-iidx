<?php
declare(strict_types=1);

namespace Iidx;

require __DIR__ . '/_app/bootstrap.php';
headers();

$mode = $_GET['mode'] ?? 'all';
if (!is_string($mode) || !isset(OVERLAY_MODES[$mode])) {
    $mode = 'all';
}
$modes = $mode === 'all' ? ['1p', '2p', 'dp', 'waiting'] : [$mode];
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>IIDX Live Overlay</title>
    <link rel="stylesheet" href="assets/overlay.css">
    <script src="assets/poll.js" defer></script>
    <script src="assets/overlay.js" defer></script>
</head>
<body>
    <main id="overlay" data-settings="<?= escape(json((object) settingsFrom($_GET))) ?>">
        <?php foreach ($modes as $section): ?>
            <section class="overlay-section" data-section="<?= $section ?>" hidden>
                <p class="overlay-label" hidden><?= escape(OVERLAY_MODES[$section]) ?></p>
                <div class="overlay-names"></div>
            </section>
        <?php endforeach; ?>
    </main>
</body>
</html>
