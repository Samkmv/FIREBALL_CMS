<?php
use App\Services\UtmAnalyticsService;

$examples = [
    'utm_source' => 'telegram',
    'utm_medium' => 'social',
    'utm_campaign' => 'summer_sale',
    'utm_content' => 'banner_1',
    'utm_term' => return_translation('admin_utm_generator_example_term'),
    'utm_id' => '12345',
];
?>
<section class="fb-card fb-analytics-panel" id="utm-generator" aria-labelledby="utm-generator-title">
    <h2 class="h5 mb-3" id="utm-generator-title"><?= print_translation('admin_utm_generator') ?></h2>
    <form class="fb-analytics-filters fb-utm-fields" data-utm-generator
          data-invalid-url="<?= htmlSC(return_translation('admin_utm_invalid_url')) ?>"
          data-copied="<?= htmlSC(return_translation('admin_utm_copied')) ?>"
          data-copy-failed="<?= htmlSC(return_translation('admin_utm_copy_failed')) ?>">
        <div class="fb-analytics-filter-search">
            <label class="form-label" for="utm-target"><?= print_translation('admin_utm_target') ?></label>
            <input id="utm-target" type="url" class="form-control" placeholder="https://example.com/catalog" required maxlength="8192"
                   aria-describedby="utm-target-hint" data-utm-target>
            <p class="form-text mb-0" id="utm-target-hint"><?= print_translation('admin_utm_generator_hint_target') ?></p>
        </div>
        <?php foreach (\App\Services\UtmAttribution::FIELDS as $field): ?>
            <div>
                <label class="form-label" for="utm-generate-<?= $field ?>"><?= htmlSC(UtmAnalyticsService::label($field)) ?></label>
                <input id="utm-generate-<?= $field ?>" class="form-control" maxlength="255" placeholder="<?= htmlSC($examples[$field]) ?>"
                       aria-describedby="utm-hint-<?= $field ?>" data-utm-field="<?= $field ?>">
                <p class="form-text mb-0" id="utm-hint-<?= $field ?>"><?= print_translation('admin_utm_generator_hint_' . $field) ?></p>
            </div>
        <?php endforeach; ?>
        <div class="fb-analytics-filter-actions">
            <button type="submit" class="btn btn-dark rounded-pill"><?= print_translation('admin_utm_generate') ?></button>
        </div>
        <div class="fb-analytics-filter-actions" data-utm-result hidden>
            <label for="utm-generated-url" class="form-label"><?= print_translation('admin_utm_generated_url') ?></label>
            <div class="fb-utm-inline-control">
                <input id="utm-generated-url" class="form-control" type="text" readonly data-utm-url>
                <button type="button" class="btn btn-outline-secondary rounded-pill" data-utm-copy><?= print_translation('admin_utm_copy') ?></button>
            </div>
        </div>
        <p class="fb-analytics-filter-actions mb-0" role="status" data-utm-status hidden></p>
    </form>
</section>
