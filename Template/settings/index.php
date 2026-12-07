<div data-slot="settings-page">
    <div class="page-header"><h2>Packet</h2></div>
    <section data-slot="settings-section">
        <h3><?= t('Website forms') ?></h3>
        <?php if ($forms === []): ?>
            <p><?= t('No forms have been configured.') ?></p>
        <?php else: ?>
            <ul data-slot="record-list">
                <?php foreach ($forms as $form): ?>
                    <li>
                        <?= $this->url->link($this->text->e($form['name']), 'PacketSettingsController', 'edit', [
                            'plugin' => 'Packet',
                            'form_id' => $form['public_id'],
                        ]) ?>
                        <span><?= $this->text->e($projects[$form['project_id']] ?? '') ?></span>
                        <span><?= $form['enabled'] ? t('Enabled') : t('Disabled') ?></span>
                    </li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>

    <section data-slot="settings-section">
        <h3><?= t('Add a form') ?></h3>
        <?php if ($choices === []): ?>
            <p><?= t('Create an active project with public sharing disabled to accept submissions.') ?></p>
        <?php else: ?>
            <form method="get" action="<?= $this->text->e(strtok($createUrl, '?')) ?>">
                <input type="hidden" name="controller" value="PacketSettingsController">
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="plugin" value="Packet">
                <?= $this->form->label(t('Project'), 'destination') ?>
                <?= $this->form->select('destination', $choices) ?>
                <button class="btn btn-blue" type="submit"><?= t('Configure form') ?></button>
            </form>
        <?php endif ?>
    </section>
</div>
