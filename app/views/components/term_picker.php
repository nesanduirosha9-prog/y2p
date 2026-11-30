<?php
// Term picker + banner (Phase 8, semester terms): which semester a Workload
// page shows. Used by workload_distribution.php and instructor/workload.php.
//
// Expects, from the page's controller:
//   $term           TermModel term shown (null = no term is published)
//   $isCurrentTerm  true when $term is the published (current) term
//   $terms          TermModel::all(): the terms this reader may pick
// and, from the including view:
//   $termBase       the page's path, e.g. '/workload/distribution'
//   $termTab        the open tab to keep when switching (null for none)
//   $termDraftEditable  optional, true on a page where a draft CAN be set up
//                   (the Academic Calendar): its banner doesn't say "read only"
//
// A plain GET form: choosing a term reloads the page with ?term=<id>
// (js/term_picker.js submits it on change; without JS, the Show button does).
// The current term's link has no ?term=, so bookmarks keep following "now".
// Anything but the current term is read only, and the banner says so.
use app\models\TermModel;

$termOptionLabel = function (array $t): string {
    $suffix = $t['status'] === 'published' ? 'current' : strtolower(TermModel::STATUSES[$t['status']]);
    return TermModel::label($t) . ' (' . $suffix . ')';
};
$currentHref = $termBase . ($termTab ? '?tab=' . rawurlencode($termTab) : '');
?>
<div class="term-bar">
    <?php if ($terms): ?>
    <form class="term-picker" method="get" action="<?= htmlspecialchars($termBase) ?>">
        <label for="termSelect"><i class="fa-regular fa-calendar"></i> Semester</label>
        <select id="termSelect" name="term" class="wm-select term-select">
            <?php foreach ($terms as $t): ?>
                <option value="<?= htmlspecialchars($t['id']) ?>"<?= $term !== null && $t['id'] === $term['id'] ? ' selected' : '' ?>>
                    <?= htmlspecialchars($termOptionLabel($t)) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php if ($termTab): ?><input type="hidden" name="tab" value="<?= htmlspecialchars($termTab) ?>"><?php endif; ?>
        <noscript><button type="submit" class="btn-ghost">Show</button></noscript>
    </form>
    <?php endif; ?>

    <?php if ($term === null): ?>
        <p class="term-banner is-none" role="status">
            <i class="fa-solid fa-circle-info"></i>
            No semester is published yet, so there is nothing to show or change. The Timetable Officer's timetable becomes the semester once it is approved.
        </p>
    <?php elseif (!$isCurrentTerm): ?>
        <p class="term-banner is-<?= htmlspecialchars($term['status']) ?>" role="status">
            <i class="fa-solid fa-<?= $term['status'] === 'archived' ? 'box-archive' : 'pen-ruler' ?>"></i>
            <?php if ($term['status'] === 'archived'): ?>
                <strong>Archived: <?= htmlspecialchars($term['label']) ?></strong> (read only). This is how it was when the semester ended.
            <?php elseif (!empty($termDraftEditable)): ?>
                <strong>Next semester: <?= htmlspecialchars($term['label']) ?></strong> (<?= htmlspecialchars(strtolower(TermModel::STATUSES[$term['status']])) ?>). It can be set up now; it takes effect when it is published.
            <?php else: ?>
                <strong>Preview: <?= htmlspecialchars($term['label']) ?></strong> (<?= htmlspecialchars(strtolower(TermModel::STATUSES[$term['status']])) ?>, read only). Nothing here is final until it is published.
            <?php endif; ?>
            <a href="<?= htmlspecialchars($currentHref) ?>">Back to the current semester</a>
        </p>
    <?php endif; ?>
</div>
