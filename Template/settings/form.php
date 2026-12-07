<?php $editing = isset($values['public_id']); ?>
<div data-slot="settings-page">
    <div class="page-header">
        <h2><?= $editing ? t('Edit form') : t('Create form') ?></h2>
        <p><?= $this->text->e($projectName) ?></p>
    </div>
    <form method="post" action="<?= $this->url->href('PacketSettingsController', 'save', ['plugin' => 'Packet']) ?>">
        <?= $this->form->csrf() ?>
        <?= $this->form->hidden('project_id', $values) ?>
        <?= $this->form->hidden('public_id', $values) ?>
        <section data-slot="settings-section">
            <h3><?= t('Website') ?></h3>
            <?= $this->form->label(t('Form name'), 'name') ?>
            <?= $this->form->text('name', $values, [], ['required', 'maxlength="100"']) ?>
            <?= $this->form->label(t('Allowed website origin'), 'origin') ?>
            <?= $this->form->text('origin', $values, [], ['required', 'maxlength="270"', 'placeholder="https://www.example.org"']) ?>
            <p class="form-help"><?= t('Use the scheme, host, and port of the page that contains the form.') ?></p>
            <?= $this->form->label(t('Fields'), 'fields') ?>
            <?= $this->form->textarea('fields', $values, [], ['required', 'rows="6"', 'maxlength="4096"']) ?>
            <p class="form-help">
                <?= t('Enter one field per line using identifier | Label | type | requirement.') ?>
                <?= t('Types are text, textarea, and email. Use required or optional.') ?>
            </p>
        </section>
        <section data-slot="settings-section">
            <h3><?= t('Task destination') ?></h3>
            <?php if (!$editing): ?>
                <?= $this->form->label(t('Routing'), 'routing') ?>
                <?= $this->form->select('routing', [
                    'existing' => t('Choose an existing destination'),
                    'inbox' => t('Create or reuse Inbox'),
                ]) ?>
                <p class="form-help"><?= t('Inbox setup adds a swimlane and a project-wide column. Choose both fields below when using an existing destination.') ?></p>
            <?php endif ?>
            <?= $this->form->label(t('Swimlane'), 'swimlane_id') ?>
            <?= $this->form->select('swimlane_id', $lanes, $values) ?>
            <?= $this->form->label(t('Column'), 'column_id') ?>
            <?= $this->form->select('column_id', $columns, $values) ?>
            <?php if ($editing): ?>
                <?= $this->form->checkbox('enabled', t('Accept submissions'), '1', (bool) $values['enabled']) ?>
            <?php endif ?>
        </section>
        <div class="form-actions">
            <button class="btn btn-blue" type="submit"><?= $editing ? t('Save form') : t('Create form') ?></button>
            <?= $this->url->link(t('Back to forms'), 'PacketSettingsController', 'index', ['plugin' => 'Packet']) ?>
        </div>
    </form>

    <?php if ($editing): ?>
        <section data-slot="settings-section">
            <h3><?= t('Connect your website') ?></h3>
            <label for="packet-action"><?= t('Form action URL') ?></label>
            <input id="packet-action" type="text" readonly value="<?= htmlspecialchars($action, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            <label for="packet-example"><?= t('Example HTML') ?></label>
            <textarea id="packet-example" rows="10" readonly><?= htmlspecialchars($example, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
        </section>
    <?php endif ?>
</div>
