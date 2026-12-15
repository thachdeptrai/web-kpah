/* Player Combo Shop purchase confirmation & double-submit guard. */
(function () {
  'use strict';

  function formatVnd(n) {
    var v = Math.max(0, Math.floor(Number(n) || 0));
    return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + 'đ';
  }

  function init() {
    var forms = document.querySelectorAll('form[data-cb-buy-form="1"]');
    if (!forms.length) return;

    var balanceEl = document.getElementById('cb-player-balance');
    var balance = balanceEl ? Number(balanceEl.getAttribute('data-balance')) : -1;
    var dialog = document.getElementById('cb-confirm-dialog');
    var pkgEl = document.getElementById('cb-m-pkg');
    var charEl = document.getElementById('cb-m-char');
    var priceEl = document.getElementById('cb-m-price');
    var afterEl = document.getElementById('cb-m-after');
    var cancelBtn = document.getElementById('cb-modal-cancel');
    var okBtn = document.getElementById('cb-modal-ok');

    var pendingForm = null;
    var submitting = false;

    function lockForm(f) {
      submitting = true;
      var btn = f.querySelector('button[type="submit"]');
      if (btn) {
        btn.disabled = true;
        btn.textContent = 'Đang xử lý...';
      }
    }

    for (var i = 0; i < forms.length; i++) {
      forms[i].addEventListener('submit', function (event) {
        if (submitting) {
          event.preventDefault();
          return;
        }
        if (this.getAttribute('data-cb-confirmed') === '1') {
          lockForm(this);
          return;
        }
        event.preventDefault();

        var title = this.getAttribute('data-pkg-title') || 'Gói Combo';
        var price = Math.max(0, Math.floor(Number(this.getAttribute('data-pkg-price')) || 0));
        var sel = this.querySelector('select[name="char_id"]');
        var charLabel = (sel && sel.options && sel.selectedIndex >= 0) ? sel.options[sel.selectedIndex].textContent : '';
        var after = balance >= 0 ? Math.max(0, balance - price) : 0;

        if (dialog && typeof dialog.showModal === 'function' && pkgEl && charEl && priceEl && afterEl) {
          pendingForm = this;
          pkgEl.textContent = title;
          charEl.textContent = charLabel;
          priceEl.textContent = formatVnd(price);
          afterEl.textContent = balance >= 0 ? formatVnd(after) : '—';
          dialog.showModal();
          return;
        }

        // Fallback when browser lacks HTMLDialogElement.showModal()
        if (window.confirm('Xác nhận mua "' + title + '" với giá ' + formatVnd(price) + ' và gửi về Hòm thư nhân vật ' + charLabel + '?')) {
          this.setAttribute('data-cb-confirmed', '1');
          lockForm(this);
          this.submit();
        }
      });
    }

    if (cancelBtn && dialog) {
      cancelBtn.addEventListener('click', function () {
        pendingForm = null;
        if (dialog.open) dialog.close();
      });
    }
    if (okBtn && dialog) {
      okBtn.addEventListener('click', function () {
        if (!pendingForm || submitting) return;
        var f = pendingForm;
        pendingForm = null;
        if (dialog.open) dialog.close();
        f.setAttribute('data-cb-confirmed', '1');
        lockForm(f);
        f.submit();
      });
    }
  }

  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', init);
    } else {
      init();
    }
  }
})();
