(() => {
  'use strict';

  const calendar = document.querySelector('.booking-calendar');
  const form = document.querySelector('.booking-form form');
  if (!calendar || !form) return;

  const arrival = form.querySelector('[name="arrival_date"]');
  const departure = form.querySelector('[name="departure_date"]');
  if (!arrival || !departure) return;

  const controls = calendar.querySelector('.booking-calendar-controls');
  const days = calendar.querySelector('.booking-calendar-days');
  const heading = calendar.querySelector('.booking-calendar-month');
  const message = calendar.querySelector('.booking-calendar-message');
  const datesSummary = calendar.querySelector('[data-booking-dates]');
  const previous = calendar.querySelector('.booking-calendar-prev');
  const next = calendar.querySelector('.booking-calendar-next');
  const isEnglish = calendar.dataset.locale === 'en';
  const messages = JSON.parse(calendar.dataset.messages || '{}');
  const t = (key, values = {}) => (messages[key] || key).replace(/\{(\w+)\}/g,
    (_, name) => String(values[name] ?? ''));
  const plural = (name, count) => {
    const kind = new Intl.PluralRules(isEnglish ? 'en' : 'sk').select(count);
    const suffix = kind === 'one' ? 'One' : kind === 'few' ? 'Few' : 'Many';
    return t(name + suffix, { count });
  };
  const voucherNights = () => Number(form.dataset.voucherNights) || 0;
  const minimum = () => voucherNights() || (Number(calendar.dataset.minNights) || 1);
  const voucherExpiry = () => form.dataset.voucherExpires || ''; 
  const today = calendar.dataset.today;
  const until = calendar.dataset.until;

  const [firstYear, firstMonthNumber] = today.slice(0, 7).split('-').map(Number);
  const lastNightUtc = new Date(Date.parse(`${until}T00:00:00Z`) - 86400000);
  const lastYear = lastNightUtc.getUTCFullYear();
  const lastMonthNumber = lastNightUtc.getUTCMonth() + 1;
  const lastMonthIndex = Math.max(0, (lastYear - firstYear) * 12 + lastMonthNumber - firstMonthNumber);
  
  const intervals = Array.from(calendar.querySelectorAll('[data-start][data-end]'))
    .map((item) => ({ start: item.dataset.start, end: item.dataset.end }));
  const closures = Array.from(calendar.querySelectorAll('[data-closure][data-start][data-end]'))
    .map((item) => ({ start: item.dataset.start, end: item.dataset.end }));
  const isClosed = (iso) => closures.some(({ start, end }) => start <= iso && iso < end);
  const firstMonth = today.slice(0, 7);
  let monthIndex = 0;
  let selectingDeparture = Boolean(arrival.value && !departure.value);

  const dayMs = 86400000;
  const dateUtc = (iso) => Date.parse(`${iso}T00:00:00Z`);
  const addDays = (iso, count) => new Date(dateUtc(iso) + count * dayMs).toISOString().slice(0, 10);
  const nightsBetween = (start, end) => Math.round((dateUtc(end) - dateUtc(start)) / dayMs);
  const occupied = (iso) => intervals.some(({ start, end }) => start <= iso && iso < end);
  const crossesOccupied = (start, end) => intervals.some((interval) => start < interval.end && end > interval.start);
  const inRange = (iso) => iso >= today && iso < until;

  function validStay(start, end) {
    return inRange(start) && (!voucherNights() || start <= voucherExpiry()) && end > start && end <= until &&
      nightsBetween(start, end) >= minimum() && nightsBetween(start, end) <= 30 &&
      (!voucherNights() || nightsBetween(start, end) === voucherNights()) &&
      !crossesOccupied(start, end);
  }

  function notice(text) {
    message.textContent = text;
  }

  function updateDates() {
    if (datesSummary) {
      if (arrival.value && departure.value) {
        const displayDate = (iso) => {
          const [year, month, day] = iso.split('-');
          return `${day}.${month}.${year}`;
        };
        datesSummary.textContent = t('datesSummary', {
          arrival: displayDate(arrival.value), departure: displayDate(departure.value),
        });
        datesSummary.hidden = false;
      } else {
        datesSummary.textContent = '';
        datesSummary.hidden = true;
      }
    }
    render();
  }

  form.addEventListener('voucher:change', () => {
    // A voucher fixes the stay length: check-out is never chosen independently.
    if (arrival.value && voucherNights() && arrival.value > voucherExpiry()) {
      arrival.value = '';
      departure.value = '';
    }
    if (arrival.value && voucherNights()) {
      const checkout = addDays(arrival.value, voucherNights());
      if (validStay(arrival.value, checkout)) {
        departure.value = checkout;
      } else {
        arrival.value = '';
        departure.value = '';
      }
    } else if (arrival.value && departure.value && !validStay(arrival.value, departure.value)) {
      departure.value = '';
    }
    selectingDeparture = Boolean(arrival.value && !departure.value && !voucherNights());
    notice(voucherNights() ? plural('voucherSelectArrival', voucherNights()) : '');
    arrival.dispatchEvent(new Event('change', { bubbles: true }));
    updateDates();
  });

  function selectDate(iso) {
    if (arrival.value === iso) {
      arrival.value = '';
      departure.value = '';
      selectingDeparture = false;
      notice(t('selectionCancelled'));
      arrival.dispatchEvent(new Event('change', { bubbles: true }));
      updateDates();
      return;
    }
    
    if (!selectingDeparture || !arrival.value || iso <= arrival.value) {
      if (occupied(iso) || !inRange(iso)) {
        notice(t('arrivalUnavailable'));
        return;
      }
      if (voucherNights() && !validStay(iso, addDays(iso, voucherNights()))) {
        notice(t('voucherUnavailable'));
        return;
      }
      arrival.value = iso;
      departure.value = voucherNights() ? addDays(iso, voucherNights()) : '';
      selectingDeparture = !voucherNights();
      notice(voucherNights() ? (t('voucherSelected'))
        : (t('selectDeparture')));
    } else if (validStay(arrival.value, iso)) {
      departure.value = iso;
      selectingDeparture = false;
      notice(t('datesSelectedNotice'));
    } else {
      notice(t('invalidStay'));
      return;
    }
    arrival.dispatchEvent(new Event('change', { bubbles: true }));
    updateDates();
  }

  function render() {
    const [year, initialMonth] = firstMonth.split('-').map(Number);
    const date = new Date(Date.UTC(year, initialMonth - 1 + monthIndex, 1));
    heading.textContent = new Intl.DateTimeFormat(isEnglish ? 'en-GB' : 'sk-SK', {
      month: 'long', year: 'numeric', timeZone: 'UTC',
    }).format(date);
    previous.disabled = monthIndex === 0;
    next.disabled = monthIndex >= lastMonthIndex;
    days.replaceChildren();
    const labels = t('weekdays').split(',');
    for (const label of labels) {
      const cell = document.createElement('span');
      cell.className = 'booking-calendar-weekday';
      cell.textContent = label;
      days.appendChild(cell);
    }
    const offset = (date.getUTCDay() + 6) % 7;
    for (let i = 0; i < offset; i++) {
      const spacer = document.createElement('span');
      spacer.setAttribute('aria-hidden', 'true');
      days.appendChild(spacer);
    }
    const count = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + 1, 0)).getUTCDate();
    for (let d = 1; d <= count; d++) {
      const iso = `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'booking-calendar-day';
      button.textContent = String(d);
      button.setAttribute('aria-label', iso);
      const blocked = occupied(iso);
      if (blocked) button.classList.add('is-occupied');
      if (isClosed(iso)) button.classList.add('is-closed');
      if (arrival.value === iso) button.classList.add('is-arrival');
      if (departure.value === iso) button.classList.add('is-departure');
      if (arrival.value && departure.value && iso > arrival.value && iso < departure.value) {
        button.classList.add('is-selected');
      }
      const selectableCheckout = !voucherNights() && selectingDeparture && arrival.value && iso > arrival.value &&
        validStay(arrival.value, iso);
      button.disabled = (!inRange(iso) && !selectableCheckout) || (blocked && !selectableCheckout) ||
        Boolean(voucherNights() && !validStay(iso, addDays(iso, voucherNights())));
      if (blocked) button.title = t('occupiedTitle');
      if (isClosed(iso)) button.title = calendar.dataset.closedLabel || 'Unavailable';
      if (!button.disabled) button.addEventListener('click', () => selectDate(iso));
      days.appendChild(button);
    }
  }

  arrival.addEventListener('change', () => {
    if (arrival.value && (!inRange(arrival.value) || occupied(arrival.value))) {
      notice(t('arrivalUnavailableChanged'));
    }
    if (departure.value && !validStay(arrival.value, departure.value)) departure.value = '';
    selectingDeparture = Boolean(arrival.value && !departure.value && !voucherNights());
    updateDates();
  });
  departure.addEventListener('change', () => {
    selectingDeparture = Boolean(arrival.value && !departure.value && !voucherNights());
    updateDates();
  });
  form.addEventListener('submit', (event) => {
    if (!arrival.value || !departure.value || !validStay(arrival.value, departure.value)) {
      event.preventDefault();
      notice(t('invalidSelection'));
      calendar.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  });
  previous.addEventListener('click', () => { monthIndex--; render(); });
  next.addEventListener('click', () => { monthIndex++; render(); });
  controls.hidden = false;
  days.hidden = false;
  updateDates();
})();
