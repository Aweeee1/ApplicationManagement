<?php
// Shared pager: "Previous  Page [ 3 ] of 12  Go  Next". The person types the page number they want.
// Keeps the page's filters (search, status, tab...) by passing them along as hidden fields.
//   $page / $pages   current page and last page (1-based)
//   $base            address of the page, e.g. url('pages/users.php')
//   $keep            filters to keep, e.g. ['q' => $q, 'status' => $status] (empty values are dropped)
//   $label           accessible name of the navigation, e.g. 'User pages'
//   $summary         optional text on the left, e.g. 'Showing 1-15 of 40'
//   $param           name of the page parameter in the address (this site uses "p")
if (!function_exists('page_box')) {
    function page_box(int $page, int $pages, string $base, array $keep, string $label = 'Pages', string $summary = '', string $param = 'p'): void {
        if ($pages <= 1) return;
        static $n = 0; $n++;
        $keep = array_filter($keep, fn($v) => is_scalar($v) && $v !== '' && $v !== null);
        $href = fn(int $to) => $base . '?' . http_build_query($keep + [$param => $to]);
        $id = 'pageNo' . $n;
        ?>
<nav class="d-flex justify-content-between align-items-center flex-wrap gap-2 p-3" aria-label="<?= e($label) ?>">
  <span class="small text-body-secondary" role="status"><?= e($summary) ?></span>
  <form class="d-flex align-items-center gap-2" method="get" action="<?= e($base) ?>">
    <?php foreach ($keep as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
    <a class="btn btn-sm btn-outline-secondary <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= $page > 1 ? e($href($page - 1)) : '#' ?>" <?= $page <= 1 ? 'tabindex="-1" aria-disabled="true"' : '' ?> aria-label="Previous page"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
    <label class="small mb-0" for="<?= $id ?>">Page</label>
    <input class="form-control form-control-sm text-center" style="width:5rem" type="number" id="<?= $id ?>" name="<?= e($param) ?>" value="<?= $page ?>" min="1" max="<?= $pages ?>" step="1" inputmode="numeric" required aria-label="Go to page number">
    <span class="small text-body-secondary">of <?= $pages ?></span>
    <button class="btn btn-sm btn-primary" type="submit">Go</button>
    <a class="btn btn-sm btn-outline-secondary <?= $page >= $pages ? 'disabled' : '' ?>" href="<?= $page < $pages ? e($href($page + 1)) : '#' ?>" <?= $page >= $pages ? 'tabindex="-1" aria-disabled="true"' : '' ?> aria-label="Next page"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
  </form>
</nav>
        <?php
    }
}
