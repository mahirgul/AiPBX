<?php
/**
 * Admin → Help: offline docs browser, curated capability guides, and server CLI reference.
 *
 * @var list<array{name: string, title: string, plugin: bool, has_diagram: bool, diagram_count: int}> $docs
 * @var list<array{name: string, title: string, plugin: bool, has_diagram: bool, diagram_count: int}> $diagramDocs
 * @var list<array{icon: string, doc: string, title_key: string, desc_key: string, links: list<array{href: string, label_key: string}>}> $quickGuides
 * @var list<array{command: string, desc_key: string, doc: string}> $cliTools
 * @var string $wikiUrl
 * @var string $activeTab
 * @var string $current
 * @var string $html  rendered by DocsService (escaped Markdown)
 * @var string $query
 * @var list<array{name: string, title: string, hits: list<array{line: string, anchor: string}>}> $results
 * @var bool $notFound
 */
?>
<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/help.css'); ?>">

<div class="card tabbed-page">
    <?php echo uiPageHeaderOpen('fa-book-open', t('help.title'), 'helpGuideBox'); ?>
    <?php echo uiPageHeaderActions(); ?>
        <a href="<?php echo h($wikiUrl); ?>" target="_blank" rel="noopener noreferrer"
           class="btn btn-secondary btn-compact-icon btn-sm"
           data-tip="<?php echo h(t('help.action_wiki')); ?>"
           aria-label="<?php echo h(t('help.action_wiki')); ?>">
            <i class="fab fa-github" aria-hidden="true"></i>
        </a>
        <a href="/my-phone?tab=appearance"
           class="btn btn-secondary btn-compact-icon btn-sm"
           data-tip="<?php echo h(t('help.action_appearance')); ?>"
           aria-label="<?php echo h(t('help.action_appearance')); ?>">
            <i class="fas fa-palette" aria-hidden="true"></i>
        </a>
        <a href="/help?doc=README"
           class="btn btn-secondary btn-compact-icon btn-sm"
           data-tip="<?php echo h(t('help.action_index')); ?>"
           aria-label="<?php echo h(t('help.action_index')); ?>">
            <i class="fas fa-list" aria-hidden="true"></i>
        </a>
        <a href="/health"
           class="btn btn-secondary btn-compact-icon btn-sm"
           data-tip="<?php echo h(t('help.action_health')); ?>"
           aria-label="<?php echo h(t('help.action_health')); ?>">
            <i class="fas fa-heart-pulse" aria-hidden="true"></i>
        </a>
    <?php echo uiPageHeaderClose(); ?>

    <?php echo uiHelpBoxOpen('helpGuideBox', t('help.guide_title')); ?>
        <p><?php echo h(t('help.guide_body')); ?></p>
    <?php echo uiHelpBoxClose(); ?>

    <?php echo uiTabs([
        'docs' => ['label' => t('help.tab_docs'), 'icon' => 'fa-book-open'],
        'guides' => ['label' => t('help.tab_guides'), 'icon' => 'fa-compass'],
        'cli' => ['label' => t('help.tab_cli'), 'icon' => 'fa-terminal'],
    ], $activeTab); ?>

    <div data-tab-pane="docs"<?php echo $activeTab !== 'docs' ? ' hidden' : ''; ?>>
        <div class="help-layout">
            <aside class="card help-nav">
                <form method="GET" action="/help" class="help-search">
                    <input type="search" name="q" class="form-control" value="<?php echo h($query); ?>" placeholder="<?php echo h(t('help.search_placeholder')); ?>" maxlength="100">
                </form>
                <nav>
                    <div class="text-muted u-fs-11 u-fw-600 u-uppercase u-mb-4 u-mt-6">
                        <i class="fas fa-book u-mr-4" aria-hidden="true"></i><?php echo h(t('help.section_core')); ?>
                    </div>
                    <?php $shownPluginHeader = false; ?>
                    <?php foreach ($docs as $d): ?>
                        <?php if ($d['plugin'] && !$shownPluginHeader): $shownPluginHeader = true; ?>
                            <div class="text-muted u-fs-11 u-fw-600 u-uppercase u-mb-4 u-mt-12 help-nav-section-label">
                                <i class="fas fa-puzzle-piece u-mr-4" aria-hidden="true"></i><?php echo h(t('help.section_plugins')); ?>
                            </div>
                        <?php endif; ?>
                        <a href="/help?doc=<?php echo h($d['name']); ?>" class="help-link u-flex-between<?php echo $d['name'] === $current ? ' active' : ''; ?>">
                            <span><?php echo h($d['title']); ?></span>
                            <?php if ($d['has_diagram']): ?>
                                <i class="fas fa-diagram-project u-fs-10 u-muted" data-tip="<?php echo h(t('help.has_diagram')); ?>" aria-hidden="true"></i>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
            </aside>

            <section class="card help-content">
                <?php if ($query !== ''): ?>
                    <h2 class="help-results-title"><?php echo h(sprintf(t('help.results_for'), $query)); ?></h2>
                    <?php if ($results === []): ?>
                        <p class="text-muted"><?php echo h(t('help.no_results')); ?></p>
                    <?php endif; ?>
                    <?php foreach ($results as $r): ?>
                        <h3 class="help-result-doc"><a href="/help?doc=<?php echo h($r['name']); ?>"><?php echo h($r['title']); ?></a></h3>
                        <ul class="help-hits">
                            <?php foreach ($r['hits'] as $hit): ?>
                                <li><a href="/help?doc=<?php echo h($r['name']); ?><?php echo $hit['anchor'] !== '' ? '#' . h($hit['anchor']) : ''; ?>"><?php echo h(mb_strimwidth($hit['line'], 0, 220, '…')); ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endforeach; ?>
                <?php elseif ($notFound): ?>
                    <p class="text-muted"><?php echo h(t('help.not_found')); ?></p>
                <?php else: ?>
                    <article class="doc-body"><?php echo $html; ?></article>
                <?php endif; ?>
            </section>
        </div>
    </div>

    <div data-tab-pane="guides"<?php echo $activeTab !== 'guides' ? ' hidden' : ''; ?>>
        <div class="u-grid-3 u-mb-20">
            <?php foreach ($quickGuides as $guide): ?>
                <div class="card u-mb-0 u-p-20">
                    <div class="u-flex-between u-mb-8">
                        <div class="u-flex-center">
                            <i class="fas <?php echo h($guide['icon']); ?> u-primary" aria-hidden="true"></i>
                            <a href="/help?doc=<?php echo h($guide['doc']); ?>" class="u-strong u-fs-14">
                                <?php echo h(t($guide['title_key'])); ?>
                            </a>
                        </div>
                        <a href="/help?doc=<?php echo h($guide['doc']); ?>"
                           class="btn btn-secondary btn-compact-icon btn-xs"
                           data-tip="<?php echo h(t('help.open_guide')); ?>"
                           aria-label="<?php echo h(t('help.open_guide')); ?>">
                            <i class="fas fa-arrow-right" aria-hidden="true"></i>
                        </a>
                    </div>
                    <div class="u-fs-12 u-muted u-mb-10"><?php echo h(t($guide['desc_key'])); ?></div>
                    <?php if ($guide['links'] !== []): ?>
                        <div class="u-flex-gap u-wrap">
                            <?php foreach ($guide['links'] as $lnk): ?>
                                <a href="<?php echo h($lnk['href']); ?>" class="badge badge-primary">
                                    <?php echo h(t($lnk['label_key'])); ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($diagramDocs !== []): ?>
            <div class="card u-mb-0 u-p-20">
                <div class="u-flex-center u-mb-10">
                    <i class="fas fa-diagram-project u-primary" aria-hidden="true"></i>
                    <span class="u-strong u-fs-14"><?php echo h(t('help.section_diagrams')); ?></span>
                </div>
                <div class="u-flex-gap u-wrap">
                    <?php foreach ($diagramDocs as $dd): ?>
                        <a href="/help?doc=<?php echo h($dd['name']); ?>" class="btn btn-secondary btn-sm keep-label" data-keep-label="1">
                            <i class="fas fa-diagram-project u-primary" aria-hidden="true"></i>
                            <span><?php echo h($dd['title']); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div data-tab-pane="cli"<?php echo $activeTab !== 'cli' ? ' hidden' : ''; ?>>
        <?php echo uiTableOpen([
            t('help.cli_col_command'),
            t('help.cli_col_purpose'),
            ['label' => t('common.actions'), 'class' => 'text-right'],
        ]); ?>
            <?php foreach ($cliTools as $tool): ?>
                <tr>
                    <td class="u-nowrap"><code><?php echo h($tool['command']); ?></code></td>
                    <td class="u-fs-13"><?php echo h(t($tool['desc_key'])); ?></td>
                    <td class="table-actions-cell">
                        <a href="/help?doc=<?php echo h($tool['doc']); ?>"
                           class="btn btn-secondary btn-compact-icon btn-xs"
                           data-tip="<?php echo h(t('help.open_guide')); ?>"
                           aria-label="<?php echo h(t('help.open_guide')); ?>">
                            <i class="fas fa-book-open" aria-hidden="true"></i>
                        </a>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php echo uiTableClose(); ?>

        <div class="u-mt-12 u-flex-between">
            <a href="/help?doc=cli" class="btn btn-secondary btn-sm keep-label" data-keep-label="1">
                <i class="fas fa-terminal" aria-hidden="true"></i>
                <span><?php echo h(t('help.cli_full_ref')); ?></span>
            </a>
            <a href="<?php echo h($wikiUrl); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm keep-label" data-keep-label="1">
                <i class="fab fa-github" aria-hidden="true"></i>
                <span><?php echo h(t('help.action_wiki')); ?></span>
            </a>
        </div>
    </div>
</div>
