<?php
/**
 * "Try it": a bare page on the portal's own origin with the widget's embed
 * code, so an administrator can test a widget before putting it on a website.
 *
 * @var array $widget
 * @var string $embed
 */
?><!DOCTYPE html>
<html lang="<?php echo htmlspecialchars((string) $widget['language']); ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?php echo htmlspecialchars(t('web_widgets.try') . ' — ' . $widget['name']); ?></title>
    <link rel="stylesheet" href="<?php echo asset('/assets/css/variables.css'); ?>">
    <?php echo uiStylesheets(); ?>
    <link rel="stylesheet" href="<?php echo asset('/assets/css/fontawesome.min.css'); ?>">
    <link rel="stylesheet" href="<?php echo asset('/assets/css/style.css'); ?>">
</head>
<body class="u-p-20">
<main class="card u-maxw-640 u-m-0-auto">
    <?php echo uiPageHeader('fa-headset', htmlspecialchars((string) $widget['name'])); ?>
    <p><?php echo t('web_widgets.try_desc'); ?></p>
    <?php if ((int) $widget['is_active'] !== 1): ?>
        <p><strong><?php echo t('web_widgets.try_inactive'); ?></strong></p>
    <?php endif; ?>
    <pre class="u-bg-bg-input u-p-16 u-white-space-pre-wrap u-word-break-break-all"><code><?php echo htmlspecialchars($embed); ?></code></pre>
</main>
<?php echo $embed; ?>
</body>
</html>
