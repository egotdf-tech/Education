const form = document.querySelector('#application');
const status = form.querySelector('[role="status"]');
const submit = form.querySelector('button');
const selectedCourse = new URL(location.href).searchParams.get('course');
if (Array.from(form.elements.course.options).some(option => option.value === selectedCourse)) {
  form.elements.course.value = selectedCourse;
}

let lastPayload;
let key;
form.addEventListener('submit', async event => {
  event.preventDefault();
  if (submit.disabled) return;
  const payload = JSON.stringify(Object.fromEntries(new FormData(form)));
  if (payload !== lastPayload) {
    lastPayload = payload;
    key = crypto.randomUUID();
  }
  submit.disabled = true;
  status.textContent = 'Отправляем тестовую заявку…';
  try {
    const response = await fetch('/api/applications', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Idempotency-Key': key },
      body: payload
    });
    if (!response.ok) throw new Error('Ошибка тестового обработчика');
    status.textContent = 'Тестовый обработчик принял заявку.';
  } catch {
    status.textContent = 'Заявку не удалось отправить. Попробуйте ещё раз.';
  } finally {
    submit.disabled = false;
  }
});
