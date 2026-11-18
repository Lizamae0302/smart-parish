//certificate-request.js
(() => {
  const modal = document.getElementById('cr-modal');
  if (!modal) return;

  const form = document.getElementById('cr-form'),
    steps = [...form.querySelectorAll('.cr-step')],
    progress = [...modal.querySelectorAll('.cr-progress span')],
    back = document.getElementById('cr-back'),
    next = document.getElementById('cr-next'),
    submit = document.getElementById('cr-submit');
  let step = 0;

  const show = n => {
    step = n;
    steps.forEach((s, i) => s.hidden = i !== n);
    progress.forEach((s, i) => s.classList.toggle('active', i === n));
    back.hidden = n === 0;
    next.hidden = n === 3;
    submit.hidden = n !== 3;
    modal.querySelector('.cr-body').scrollTop = 0;
  };

  document.querySelectorAll('[data-category]').forEach(b => b.addEventListener('click', () => {
    form.querySelector('#cr-category').value = b.dataset.category;
    form.querySelector('#cr-category-view').value = b.dataset.category;
    modal.querySelector('#cr-title').textContent = 'Request ' + b.querySelector('strong').textContent;
    modal.hidden = false;
    document.body.classList.add('cr-open');
    show(0);
  }));

  const close = () => {
    modal.hidden = true;
    document.body.classList.remove('cr-open');
  };
  modal.querySelectorAll('[data-cr-close]').forEach(b => b.addEventListener('click', close));

  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && !confirmation.hidden) dismissConfirmation();
    else if (e.key === 'Escape' && !modal.hidden) close();
  });

  back.addEventListener('click', () => show(Math.max(0, step - 1)));

  function valid() {
    for (const el of steps[step].querySelectorAll('input,select,textarea')) {
      if (el.disabled) continue;
      if (!el.checkValidity()) {
        el.reportValidity();
        return false;
      }
    }

    const isPermit = form.elements.category.value === 'permit';
    if (step === 1 && !isPermit &&
        !form.elements.event_date.value &&
        !form.elements.sacrament_year.value) {
      alert('Enter the exact record date or approximate sacrament year.');
      return false;
    }

    return true;
  }

  next.addEventListener('click', () => {
    if (valid()) show(Math.min(3, step + 1));
  });

  const confirmation = document.getElementById('cr-confirm-overlay');
  if (confirmation && confirmation.parentElement !== document.body) document.body.appendChild(confirmation);
  const confirmAccept = document.getElementById('cr-confirm-accept'),
    confirmCancel = document.getElementById('cr-confirm-cancel');
  let confirmed = false;

  form.addEventListener('submit', e => {
    if (!valid()) {
      e.preventDefault();
      return;
    }
    if (!confirmed) {
      e.preventDefault();
      confirmation.hidden = false;
      confirmAccept.focus();
      return;
    }
    submit.disabled = true;
    submit.textContent = 'Submitting…';
    confirmAccept.disabled = true;
  });

  const dismissConfirmation = () => {
    confirmation.hidden = true;
    submit.focus();
  };
  confirmCancel.addEventListener('click', dismissConfirmation);
  confirmation.addEventListener('click', e => {
    if (e.target === confirmation) dismissConfirmation();
  });
  confirmAccept.addEventListener('click', () => {
    if (confirmed) return;
    confirmed = true;
    confirmation.hidden = true;
    form.requestSubmit(submit);
  });

  const success = document.querySelector('[data-submission-success]');
  if (success && success.parentElement !== document.body) document.body.appendChild(success);
  success?.querySelector('[data-submission-success-close]')?.addEventListener('click', () => {
    success.remove();
    document.body.classList.remove('cr-open');
    document.getElementById('certificate-history')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });

  const phone = form.elements.requester_phone;
  phone?.addEventListener('input', () => {
    phone.value = phone.value.replace(/\D/g, '').slice(0, 11);
  });

  const idInput = form.querySelector('input[name="id_document[]"]'),
    idList = document.getElementById('cr-id-selected'),
    addId = document.getElementById('cr-add-id');
  let chosenIds = [];
  const fileKey = f => [f.name, f.size, f.lastModified].join(':');

  function renderIds() {
    idList.replaceChildren();
    if (!chosenIds.length) {
      const empty = document.createElement('span');
      empty.className = 'muted';
      empty.textContent = 'No files selected';
      idList.append(empty);
    }
    chosenIds.forEach((file, index) => {
      const row = document.createElement('div');
      row.className = 'cr-id-row';
      const name = document.createElement('span');
      name.textContent = file.name;
      name.title = file.name;
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.textContent = 'Remove';
      remove.setAttribute('aria-label', 'Remove ' + file.name);
      remove.addEventListener('click', () => {
        chosenIds.splice(index, 1);
        syncIds();
      });
      row.append(name, remove);
      idList.append(row);
    });
  }

  function syncIds() {
    const transfer = new DataTransfer();
    chosenIds.forEach(f => transfer.items.add(f));
    idInput.files = transfer.files;
    renderIds();
  }

  idInput.addEventListener('change', () => {
    const incoming = [...idInput.files];
    incoming.forEach(file => {
      if (!chosenIds.some(existing => fileKey(existing) === fileKey(file))) chosenIds.push(file);
    });
    syncIds();
  });

  addId.addEventListener('click', () => {
    const picker = document.createElement('input');
    picker.type = 'file';
    picker.accept = idInput.accept;
    picker.multiple = true;
    picker.style.display = 'none';
    document.body.append(picker);
    picker.addEventListener('change', () => {
      [...picker.files].forEach(file => {
        if (!chosenIds.some(existing => fileKey(existing) === fileKey(file))) chosenIds.push(file);
      });
      syncIds();
      picker.remove();
    }, { once: true });
    picker.click();
  });

  const relationship = document.getElementById('cr-relationship'),
    auth = document.getElementById('cr-authorized');
  relationship.addEventListener('change', () => {
    const yes = relationship.value === 'Authorized Representative';
    auth.hidden = !yes;
    auth.querySelectorAll('input').forEach(i => i.required = yes);
  });

  const fulfillment = document.getElementById('cr-fulfillment'),
    delivery = document.getElementById('cr-delivery');
  function updateDelivery() {
    const active = fulfillment.value === 'courier';
    delivery.hidden = !active;
    delivery.querySelectorAll('[data-province],[data-city],[data-barangay],input[name="delivery_street"],input[name="delivery_zip"]')
      .forEach(el => el.required = active);
  }
  fulfillment.addEventListener('change', updateDelivery);
  updateDelivery();

  const zip = form.elements.delivery_zip;
  zip?.addEventListener('input', () => zip.value = zip.value.replace(/\D/g, '').slice(0, 4));

  const receipt = document.getElementById('cr-receipt');
  const paymentInputs = [...form.querySelectorAll('input[name="payment_method"]')];
  function updatePayment() {
    const online = form.querySelector('input[name="payment_method"]:checked')?.value === 'online';
    receipt.hidden = !online;
    const file = receipt.querySelector('input[type="file"]');
    if (file) file.required = online;
  }
  paymentInputs.forEach(r => r.addEventListener('change', updatePayment));
  updatePayment();

  document.querySelectorAll('[data-copy-gcash]').forEach(button => button.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(button.dataset.copyGcash);
      const old = button.textContent;
      button.textContent = 'Copied!';
      setTimeout(() => button.textContent = old, 1500);
    } catch (e) {
      window.prompt('Copy GCash number:', button.dataset.copyGcash);
    }
  }));

  const lightbox = document.getElementById('cr-qr-lightbox');
  document.getElementById('cr-qr-open')?.addEventListener('click', () => {
    lightbox.hidden = false;
  });
  lightbox?.querySelectorAll('[data-cr-qr-close]').forEach(b => b.addEventListener('click', () => lightbox.hidden = true));
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && lightbox) lightbox.hidden = true;
  });
})();