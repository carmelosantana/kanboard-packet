<div class="page-header"><h2>Packet</h2></div>

<div data-slot="settings-page" data-layout="split">
    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Forms') ?></h3></header>
        <div data-part="body">
            <?php if ($forms === []): ?>
                <p><?= t('No forms have been configured.') ?></p>
            <?php else: ?>
                <div data-slot="record-list">
                    <?php foreach ($forms as $form): ?>
                        <div data-part="record">
                            <div data-part="title">
                                <?= $this->url->link($this->text->e($form['name']), 'PacketSettingsController', 'edit', [
                                    'plugin' => 'Packet',
                                    'form_id' => $form['public_id'],
                                ]) ?>
                                <span data-slot="pill" data-tone="<?= $form['enabled'] ? 'success' : 'neutral' ?>"><?= $form['enabled'] ? t('Enabled') : t('Disabled') ?></span>
                            </div>
                            <div data-part="meta"><?= isset($form['type']) ? 'Resend · ' : '' ?><?= $this->text->e($projects[$form['project_id']] ?? '') ?></div>
                            <div data-part="actions">
                                <?= $this->url->link(t('Edit'), 'PacketSettingsController', 'edit', [
                                    'plugin' => 'Packet',
                                    'form_id' => $form['public_id'],
                                ], false, 'btn') ?>
                            </div>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php endif ?>
        </div>
    </section>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Add a form') ?></h3></header>
        <?php if ($choices === []): ?>
            <div data-part="body">
                <p><?= t('Create an active project with public sharing disabled to accept submissions.') ?></p>
            </div>
        <?php else: ?>
            <form method="get" data-part="body" action="<?= $this->text->e(strtok($createUrl, '?')) ?>">
                <input type="hidden" name="controller" value="PacketSettingsController">
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="plugin" value="Packet">
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Project'), 'destination') ?>
                    <p class="form-help" data-part="desc" id="packet-destination-desc"><?= t('Submissions become tasks in this project.') ?></p>
                    <div data-part="control">
                        <?= $this->form->select('destination', $choices, [], [], ['aria-describedby="packet-destination-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Form type'), 'type') ?>
                    <div data-part="control">
                        <?= $this->form->select('type', ['website' => t('Website'), 'resend' => t('Resend API')]) ?>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-blue" type="submit"><?= t('Configure form') ?></button>
                </div>
            </form>
        <?php endif ?>
    </section>
</div>
