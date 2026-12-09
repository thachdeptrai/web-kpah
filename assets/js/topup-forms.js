(function () {
  'use strict';
  var manual = document.getElementById('manual-grant');
  if (manual) {
    manual.addEventListener('submit', function (event) {
      var submit = manual.querySelector('button[type=submit]');
      if (submit && submit.disabled) { event.preventDefault(); return; }
      var character = manual.querySelector('[name=char_id]');
      var currency = manual.querySelector('[name=currency]');
      var mode = manual.querySelector('[name=mode]');
      var amount = manual.querySelector('[name=quantity]');
      var c = character && character.options[character.selectedIndex];
      var m = currency && currency.options[currency.selectedIndex];
      var name = c ? c.text.split(' · ')[0] : '—';
      var msg = 'CỘNG TÀI NGUYÊN CHO NHÂN VẬT\n\n' +
        'Nhân vật: ' + name + '\n' +
        'Tài nguyên: ' + (m ? m.text : '—') + '\n' +
        'Số ' + (mode && mode.value === 'vnd' ? 'VNĐ' : 'tài nguyên') + ': ' + (amount ? amount.value : '—') + '\n\n' +
        'Chỉ tiếp tục khi nhân vật đã THOÁT GAME và bạn đã xác minh chính xác số cộng.';
      if (!window.confirm(msg)) { event.preventDefault(); return; }
      if (submit) { submit.disabled = true; submit.textContent = 'Đang xử lý…'; }
    });
  }
  var card = document.getElementById('card-topup-form');
  var estimate = document.getElementById('tp-estimate');
  if (card && estimate) {
    var amountField = card.querySelector('[name=amount]');
    var currencyField = card.querySelector('[name=currency]');
    var telcoField=card.querySelector('[name=telco]');
    // The provider catalog is authoritative for supported wallet denominations.
    var catalog={};
    try{catalog=JSON.parse(card.getAttribute('data-card-catalog')||'{}');}catch(e){}
    function fillAmounts(){
      var previous=amountField.value;
      var amounts=catalog[telcoField.value]||[];
      amountField.textContent='';
      var placeholder=document.createElement('option');
      placeholder.value='';placeholder.textContent=amounts.length?'Chọn mệnh giá':'Chọn loại thẻ trước';
      amountField.appendChild(placeholder);
      amounts.forEach(function(value){
        var option=document.createElement('option');
        option.value=String(value);
        option.textContent=Number(value).toLocaleString('vi-VN')+'đ';
        amountField.appendChild(option);
      });
      amountField.disabled=!amounts.length;
      if(amounts.indexOf(Number(previous))!==-1)amountField.value=previous;
    }
    var tick=0;
    var recalc=function(){
      var amount=Number(amountField.value);
      var telco=telcoField.value;
      var current=++tick;
      if(!telco||!Number.isSafeInteger(amount)||(catalog[telco]||[]).indexOf(amount)===-1){
        estimate.textContent='Chọn loại thẻ và mệnh giá để xem chiết khấu.';return;
      }
      estimate.textContent='Đang lấy phí từ Thẻ Siêu Rẻ…';
      fetch('/api/card-fees?telco='+encodeURIComponent(telco)+'&amount='+amount,{credentials:'same-origin'})
        .then(function(r){return r.json();})
        .then(function(quote){
          if(current!==tick)return;
          if(!quote.ok||!Number.isSafeInteger(Number(quote.net))){estimate.textContent=quote.message||'Chưa có báo giá cho loại thẻ này.';return;}
          estimate.textContent='Chiết khấu Thẻ Siêu Rẻ: '+quote.fee+'% · Ví VNĐ nhận dự kiến: '+Number(quote.net).toLocaleString('vi-VN')+'đ. '+(quote.stale?'Bảng phí lưu gần nhất (có thể đã thay đổi). ':'')+(quote.updated_at?'Cập nhật: '+new Date(quote.updated_at*1000).toLocaleString('vi-VN')+'. ':'')+'Số thực nhận cuối cùng do đối tác xác nhận.';
        }).catch(function(){if(current===tick)estimate.textContent='Chưa tải được bảng phí từ đối tác.';});
    };
    var timer;
    function scheduled(){clearTimeout(timer);timer=setTimeout(recalc,350);}
    amountField.addEventListener('change',scheduled);
    if(currencyField)currencyField.addEventListener('change',scheduled);
    telcoField.addEventListener('change',function(){fillAmounts();recalc();});
    fillAmounts();
    recalc();
  }
})();
