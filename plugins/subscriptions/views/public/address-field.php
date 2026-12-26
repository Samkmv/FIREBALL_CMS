<?php
$addressId = 'subscriptions-address-' . $key;
$addressHintId = $addressId . '-hint';
?>
<div class="subscriptions-address-field<?= $key === 'street' ? ' position-relative' : '' ?>" data-address-field="<?= htmlSC($key) ?>">
    <?php if ($key === 'city'): ?>
    <div data-address-enhanced hidden>
        <select class="form-select" name="<?= htmlSC($name) ?>" data-address-select="<?= htmlSC($key) ?>"
                aria-label="<?= htmlSC((string)$field['label']) ?>" aria-describedby="<?= htmlSC($addressHintId) ?>"
                disabled <?= $field['is_required'] ? 'required' : '' ?>>
            <option value=""><?= htmlSC(FireballPluginSubscriptions::t('subscriptions_address_choose')) ?></option>
            <?php if (trim((string)$fieldValue) !== ''): ?>
                <option value="<?= htmlSC((string)$fieldValue) ?>" selected><?= htmlSC((string)$fieldValue) ?></option>
            <?php endif; ?>
        </select>
    </div>
    <?php endif; ?>
    <input class="form-control" id="<?= htmlSC($addressId) ?>" type="text" name="<?= htmlSC($name) ?>"
           value="<?= htmlSC((string)$fieldValue) ?>" placeholder="<?= htmlSC((string)$field['placeholder']) ?>"
           autocomplete="<?= $key === 'city' ? 'address-level2' : 'off' ?>" data-address-input="<?= htmlSC($key) ?>"
           aria-label="<?= htmlSC((string)$field['label']) ?>"
           <?php if ($key !== 'house'): ?>aria-describedby="<?= htmlSC($addressHintId) ?>"<?php endif; ?>
           <?= $key === 'street' ? 'maxlength="190"' : '' ?>
           <?= $field['is_required'] ? 'required' : '' ?>>
    <?php if ($key === 'street'): ?>
        <div class="list-group position-absolute start-0 end-0 shadow-sm z-3"
             id="<?= htmlSC($addressId . '-options') ?>" data-address-street-options role="listbox"
             aria-label="<?= htmlSC((string)$field['label']) ?>" hidden></div>
    <?php endif; ?>
    <?php if ($key !== 'house'): ?>
        <div class="form-text" id="<?= htmlSC($addressHintId) ?>" data-address-status aria-live="polite">
            <?= htmlSC(FireballPluginSubscriptions::t('subscriptions_' . $key . '_suggest_hint')) ?>
        </div>
    <?php endif; ?>
</div>
