<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

/**
 * Return true if the document's published_at is set and still in the future.
 * NULL published_at means "publish immediately", so it is always available.
 */
function is_not_yet_published(array $doc): bool {
    if ($doc['published_at'] === null) {
        return false;
    }
    return strtotime($doc['published_at']) > time();
}

function render_not_yet_available(): void {
    http_response_code(403);
    render_header('Not available');
    ?>
    <div class="centered-message">
        <h1>This document is not yet available</h1>
        <p>Check back later — it hasn't been published yet.</p>
    </div>
    <?php
    render_footer();
    exit;
}

$token = trim($_GET['token'] ?? '');
$slug  = trim($_GET['slug']  ?? '');

if ($slug !== '') {
    // Look up the document directly by slug; no share token required.
    $stmt = db()->prepare('SELECT * FROM documents WHERE slug = ?');
    $stmt->execute([$slug]);
    $doc = $stmt->fetch();

    if (!$doc) {
        http_response_code(404);
        render_header('Not found');
        ?>
        <div class="centered-message">
            <h1>Document not found</h1>
            <p>No document exists with the slug <code><?= h($slug) ?></code>.</p>
        </div>
        <?php
        render_footer();
        exit;
    }

    if (is_not_yet_published($doc)) {
        render_not_yet_available();
    }

    // Slug-based view: no recipient email context.
    render_header($doc['title']);
    ?>
    <h1 class="page-title"><?= h($doc['title']) ?></h1>
    <pre class="doc-body"><?= h($doc['body']) ?></pre>
    <?php
    render_footer();
    exit;
}

// Fall back to the original share-token lookup.
$stmt = db()->prepare('
    SELECT d.*, s.recipient_email
    FROM shares s
    JOIN documents d ON d.id = s.document_id
    WHERE s.token = ?
');
$stmt->execute([$token]);
$doc = $stmt->fetch();

if (!$doc) {
    http_response_code(404);
    render_header('Not found');
    ?>
    <div class="centered-message">
        <h1>Share link not found</h1>
        <p>The link you used is invalid or has been removed.</p>
    </div>
    <?php
    render_footer();
    exit;
}

if (is_not_yet_published($doc)) {
    render_not_yet_available();
}

render_header($doc['title']);
?>

<h1 class="page-title"><?= h($doc['title']) ?></h1>
<p class="meta">Shared with <?= h($doc['recipient_email']) ?></p>

<pre class="doc-body"><?= h($doc['body']) ?></pre>

<?php render_footer(); ?>
