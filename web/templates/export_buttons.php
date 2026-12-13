<?php
// PDF / Excel download of the report as currently filtered (ReportExport).
// The page's controller answers ?export=pdf|xlsx with the same filters.
// data-no-spa + download: a normal browser download, never through the SPA router.
$__exportUrl = function (string $format) {
    $q = $_GET;
    unset($q['page']);
    $q['export'] = $format;
    return strtok($_SERVER['REQUEST_URI'] ?? '', '?') . '?' . http_build_query($q);
};
?>
<a href="<?php echo htmlspecialchars($__exportUrl('pdf')); ?>" class="btn btn-icon btn-secondary btn-sm" data-no-spa="true" download data-tip="<?php echo htmlspecialchars(t('export.pdf_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('export.btn_pdf'), ENT_QUOTES); ?>"><i class="fas fa-file-pdf" style="color: #dc2626;" aria-hidden="true"></i></a>
<a href="<?php echo htmlspecialchars($__exportUrl('xlsx')); ?>" class="btn btn-icon btn-secondary btn-sm" data-no-spa="true" download data-tip="<?php echo htmlspecialchars(t('export.xlsx_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('export.btn_xlsx'), ENT_QUOTES); ?>"><i class="fas fa-file-excel" style="color: #16a34a;" aria-hidden="true"></i></a>
