<?php 

require_once __DIR__ . '/inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/inc/partial_only.php'; ?>
<!-- Global Confirmation Modal -->
<div id="wccGlobalConfirmModal" class="wcc-modal" role="dialog" aria-modal="true" aria-labelledby="wccModalTitle" aria-describedby="wccConfirmMessage" data-cn="<?= WCC_CN ?>" data-css="display: none; position: fixed; inset: 0; background: rgba(2, 6, 23, 0.6); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px); z-index: 99999; align-items: center; justify-content: center;">
    <div class="wcc-modal-content" data-cn="<?= WCC_CN ?>" data-css="background: var(--modal-bg); border: 1px solid var(--panel-border); border-radius: var(--radius-lg); padding: 30px; width: 90%; max-width: 400px; box-shadow: var(--shadow-3); transform: translateY(-20px); opacity: 0; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); display: flex; flex-direction: column; gap: 20px; animation: none;">
        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 15px;">
            <div id="wccModalIcon" aria-hidden="true" data-cn="<?= WCC_CN ?>" data-css="background: var(--danger-bg); color: var(--danger); width: 50px; height: 50px; border-radius: var(--radius-md); display: flex; align-items: center; justify-content: center; font-size: 1.5em; flex-shrink: 0;">
                ⚠️
            </div>
            <div>
                <h3 id="wccModalTitle" data-cn="<?= WCC_CN ?>" data-css="margin: 0; color: var(--text-primary); font-size: 1.2em; font-weight: 700;"><?= __e('modal.are_you_sure') ?></h3>
                <p id="wccConfirmMessage" data-cn="<?= WCC_CN ?>" data-css="margin: 5px 0 0 0; color: var(--text-secondary); font-size: var(--fs-sm); line-height: 1.5;"></p>
            </div>
        </div>
        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 10px; justify-content: flex-end; margin-top: 10px;">
            <button type="button" id="wccConfirmCancelBtn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccConfirm()" class="btn" data-css="padding: 10px 20px;"><?= __e('btn.cancel') ?></button>
            <button type="button" id="wccConfirmActionBtn" class="btn btn-danger" data-cn="<?= WCC_CN ?>" data-css="padding: 10px 20px;"><?= __e('common.delete') ?></button>
        </div>
    </div>
</div>

