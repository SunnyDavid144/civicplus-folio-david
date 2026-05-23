<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

$staff = current_staff();
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title        = trim($_POST['title']        ?? '');
    $body         = trim($_POST['body']         ?? '');
    $slug         = trim($_POST['slug']         ?? '');
    $published_at = trim($_POST['published_at'] ?? '');

    if ($title === '' || $body === '') {
        $error = 'Title and body are required.';
    } elseif ($slug !== '' && !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
        $error = 'Slug may only contain lowercase letters, numbers, and hyphens (e.g. my-doc-2024).';
    } else {
        // Check slug uniqueness before inserting.
        if ($slug !== '') {
            $check = db()->prepare('SELECT id FROM documents WHERE slug = ?');
            $check->execute([$slug]);
            if ($check->fetch()) {
                $error = 'That slug is already in use. Please choose a different one.';
            }
        }

        if (!$error) {
            // datetime-local gives us "YYYY-MM-DDTHH:MM"; normalise to SQLite
            // datetime format "YYYY-MM-DD HH:MM:SS" (or keep NULL for immediate).
            $published_at_sql = null;
            if ($published_at !== '') {
                $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $published_at);
                if ($dt === false) {
                    $error = 'Invalid publish date format.';
                } else {
                    $published_at_sql = $dt->format('Y-m-d H:i:s');
                }
            }
        }

        if (!$error) {
            $stmt = db()->prepare('
                INSERT INTO documents (title, body, created_by, slug, published_at)
                VALUES (?, ?, ?, ?, ?)
            ');
            $stmt->execute([
                $title,
                $body,
                $staff['id'],
                $slug !== '' ? $slug : null,
                $published_at_sql,
            ]);
            $docId = (int) db()->lastInsertId();

            audit_log('create', 'document', $docId, [
                'title'        => $title,
                'slug'         => $slug !== '' ? $slug : null,
                'published_at' => $published_at_sql,
            ]);

            header('Location: /admin.php?created=' . $docId);
            exit;
        }
    }
}

$docs = db()->query('
    SELECT d.*, s.name AS creator_name
    FROM documents d
    JOIN staff s ON s.id = d.created_by
    ORDER BY d.created_at DESC
')->fetchAll();

render_header('Admin', $staff);
?>

<h1 class="page-title">Admin</h1>
<p class="page-subtitle">Create documents and generate share links for recipients.</p>

<?php if (!empty($_GET['created'])): ?>
    <div class="banner banner-success">Document #<?= (int) $_GET['created'] ?> created.</div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">New document</h2>
    <form method="post">
        <div class="form-field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" required>
        </div>
        <div class="form-field">
            <label for="body">Body</label>
            <textarea id="body" name="body" required></textarea>
        </div>
        <div class="form-field">
            <label for="slug">Custom Slug / Readable ID <span class="field-hint">(optional — lowercase letters, numbers, hyphens)</span></label>
            <input type="text" id="slug" name="slug" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="e.g. q3-report-2024" value="<?= h($_POST['slug'] ?? '') ?>">
        </div>
        <div class="form-field">
            <label for="published_at">Publish Date <span class="field-hint">(optional — leave blank to publish immediately)</span></label>
            <input type="datetime-local" id="published_at" name="published_at" value="<?= h($_POST['published_at'] ?? '') ?>">
        </div>
        <button type="submit" class="btn">Create document</button>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Documents</h2>
    <?php if (empty($docs)): ?>
        <p class="empty">No documents yet.</p>
    <?php else: ?>
        <table class="data">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Title</th>
                    <th>Slug</th>
                    <th>Creator</th>
                    <th>Created</th>
                    <th>Publishes</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($docs as $d): ?>
                    <tr>
                        <td class="id">#<?= (int) $d['id'] ?></td>
                        <td><?= h($d['title']) ?></td>
                        <td><?= $d['slug'] !== null ? '<code>' . h($d['slug']) . '</code>' : '<span class="empty">—</span>' ?></td>
                        <td><?= h($d['creator_name']) ?></td>
                        <td><?= h($d['created_at']) ?></td>
                        <td>
                            <?php if ($d['published_at'] !== null): ?>
                                <?php $isFuture = strtotime($d['published_at']) > time(); ?>
                                <span class="<?= $isFuture ? 'status-scheduled' : 'status-live' ?>">
                                    <?= $isFuture ? '⏰ ' : '✓ ' ?><?= h($d['published_at']) ?>
                                </span>
                            <?php else: ?>
                                <span class="status-live">✓ Immediate</span>
                            <?php endif ?>
                        </td>
                        <td><a href="/share.php?doc=<?= (int) $d['id'] ?>" class="btn-link">Create share →</a></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
</section>

<script>
(function () {
    const titleInput = document.getElementById('title');
    const slugInput  = document.getElementById('slug');

    if (!titleInput || !slugInput) return;

    // Track whether the user has taken manual ownership of the slug field.
    // We start dirty if the field already has a value (e.g. after a failed POST).
    let slugIsManual = slugInput.value.trim() !== '';

    /**
     * Convert an arbitrary string into a URL-safe slug:
     *   "Hello, World! 2024" → "hello-world-2024"
     */
    function toSlug(str) {
        return str
            .toLowerCase()
            .normalize('NFD')                    // decompose accented chars
            .replace(/[\u0300-\u036f]/g, '')     // strip combining diacritics
            .replace(/[^a-z0-9\s-]/g, '')        // remove everything else
            .trim()
            .replace(/[\s-]+/g, '-')             // collapse spaces/hyphens
            .replace(/^-+|-+$/g, '');            // strip leading/trailing hyphens
    }

    // Auto-fill slug from title — only when not manually overridden.
    titleInput.addEventListener('input', function () {
        if (slugIsManual) return;
        slugInput.value = toSlug(this.value);
    });

    // Mark the slug as manually controlled the moment the user types in it.
    slugInput.addEventListener('input', function () {
        // If the user clears the field entirely, hand control back to auto-fill.
        slugIsManual = this.value.trim() !== '';
    });

    // Also mark manual on direct focus + any keystroke (covers paste, etc.).
    slugInput.addEventListener('keydown', function () {
        slugIsManual = true;
    });
}());
</script>

<?php render_footer(); ?>
