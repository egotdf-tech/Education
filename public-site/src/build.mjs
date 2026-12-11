import { readFile, mkdir, writeFile, cp, readdir } from 'node:fs/promises';
import { join, resolve, dirname, posix } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const args = process.argv.slice(2);
const offline = args.includes('--offline');
const release = args.includes('--release');
if (offline && release) throw new Error('Выберите один режим сборки');
const output = resolve(args.find(arg => !arg.startsWith('--')) ?? join(root, 'dist'));
const content = JSON.parse(await readFile(join(root, 'content/site.json'), 'utf8'));
await mkdir(output, { recursive: true });
if ((await readdir(output)).length) throw new Error('Для сборки укажите пустой каталог');

const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
})[char]);
const courses = new Map(content.courses.map(course => [course.id, course]));
const teachers = new Map(content.teachers.map(teacher => [teacher.id, teacher]));
const directions = new Map(content.directions.map(direction => [direction.id, direction]));
const documents = new Map(content.documents.map(document => [document.id, document]));
for (const [index, records] of [[courses, content.courses], [teachers, content.teachers],
  [directions, content.directions], [documents, content.documents]]) {
  if (index.size !== records.length || records.some(({ id }) => typeof id !== 'string' || !/^[a-z0-9][a-z0-9-]*$/.test(id))) {
    throw new Error('Неверные или повторяющиеся идентификаторы');
  }
}
for (const course of courses.values()) {
  if (!directions.has(course.directionId)) throw new Error('Курс без направления: ' + course.id);
}
for (const { courseId, teacherId } of content.teachingAssignments) {
  if (!courses.has(courseId) || !teachers.has(teacherId)) throw new Error('Неверная связь программы и преподавателя');
}
for (const document of documents.values()) {
  if (!document.sections?.length || document.sections.some(id => !Object.hasOwn(content.sections, id))) {
    throw new Error('Неверный подраздел документа: ' + document.id);
  }
}

const courseUrl = id => '/courses/' + id + '/';
const profileUrl = id => '/sveden/employees/' + id + '/';
const sectionUrl = id => '/sveden/' + id + '/';
const documentUrl = id => '/documents/' + id + '.pdf';
const anchor = (href, label) => '<a href="' + escape(href) + '">' + escape(label) + '</a>';
const paragraphs = (values = []) => values.map(value => '<p>' + escape(value) + '</p>').join('');
const price = ({ price }) => price == null ? 'Стоимость уточняется' : new Intl.NumberFormat('ru-RU', {
  style: 'currency', currency: 'RUB', maximumFractionDigits: 2
}).format(price);
const hours = course => course.hours == null ? '' : course.hours + ' ак. ч.';
const page = name => readFile(join(root, 'content/pages', name + '.html'), 'utf8');
const render = (template, values) => template.replace(/{{(\w+)}}/g, (_, key) => {
  if (!Object.hasOwn(values, key)) throw new Error('Не заполнено поле шаблона: ' + key);
  return values[key];
});
const header = render(await page('header'), { studentPortal: escape(content.studentPortal) });
const footer = await page('footer');

async function emit(route, title, body) {
  const target = join(output, route, 'index.html');
  await mkdir(dirname(target), { recursive: true });
  const html = '<!doctype html><html lang="ru"><head><meta charset="utf-8">' +
    '<meta name="viewport" content="width=device-width, initial-scale=1">' +
    (release ? '' : '<meta name="robots" content="noindex,nofollow">') +
    '<title>' + escape(title) + ' · ' + escape(content.organization) + '</title><link rel="stylesheet" href="/site.css"></head><body>' +
    header + '<main>' + body + '</main>' + footer + '</body></html>';
  const portable = html.replace(/(href|src)="(\/[^"\s]*)"/g, (_, attribute, url) => {
    const [, pathname, suffix] = /^(.*?)([?#].*)?$/.exec(url);
    const file = pathname.endsWith('/') ? pathname + 'index.html' : pathname;
    return attribute + '="' + posix.relative(route, file) + (suffix ?? '') + '"';
  });
  await writeFile(target, offline ? portable : html);
}

await emit('/', 'Главная', await page('home'));

function catalogGroup(direction) {
  const cards = content.courses.filter(course => course.directionId === direction.id).map(course =>
    '<article class="program-card"><h3>' + anchor(courseUrl(course.id), course.title) + '</h3><p>' + escape(course.summary) +
    '</p><p class="course-price">' + [hours(course), price(course)].filter(Boolean).map(escape).join(' · ') +
    '</p><a class="program-link" href="' + courseUrl(course.id) + '">Подробнее</a></article>'
  ).join('');
  return '<div class="group" id="' + direction.id + '"><h2>' + escape(direction.title) +
    '</h2><div class="catalog-cards">' + cards + '</div><div class="catalog-photo ' + direction.id + '" aria-hidden="true"></div></div>';
}
await emit('/courses/', 'Программы ДПО', '<div class="catalog"><div class="catalog-heading"><div class="wrap">' +
  '<a href="/#directions">К выбору направления</a><h1>Программы ДПО</h1></div></div><div class="wrap section">' +
  content.directions.map(catalogGroup).join('') + '</div></div>');

for (const course of courses.values()) {
  const profiles = content.teachingAssignments.filter(item => item.courseId === course.id);
  const links = profiles.map(item => anchor(profileUrl(item.teacherId), teachers.get(item.teacherId).name));
  const template = await page('course-' + course.id);
  const load = release ? template.replace('/apply/?course=' + course.id, '/#contacts') : template;
  await emit(courseUrl(course.id), course.title, render(load, {
    title: escape(course.title), overview: escape(course.overview), price: escape(price(course)),
    kind: '<span>' + escape(course.kind) + '</span>' +
      (course.hours == null ? '' : '<span>' + escape(course.hours) + ' академических часов</span>'),
    teachers: links.length ? '<p class="course-teachers">Преподаватели · ' + links.join(', ') + '</p>' : ''
  }));
}

const profiles = new Map();
for (const teacher of teachers.values()) {
  const assignments = content.teachingAssignments.filter(item => item.teacherId === teacher.id).map(item =>
    '<li>' + anchor(courseUrl(item.courseId), courses.get(item.courseId).title) +
      paragraphs(item.disciplines) + paragraphs(item.modules) + '</li>'
  ).join('');
  profiles.set(teacher.id, render(await page('teacher-' + teacher.id), {
    name: escape(teacher.name), photo: escape(teacher.photo), assignments,
    academic: [teacher.degree && ['Учёная степень', teacher.degree], teacher.academicTitle && ['Учёное звание', teacher.academicTitle]]
      .filter(Boolean).map(([field, value]) => '<dt>' + field + '</dt><dd>' + escape(value) + '</dd>').join('')
  }));
}

function sectionNav(current) {
  return '<nav aria-label="Подразделы сведений"><h2>Подразделы</h2><ul>' + Object.entries(content.sections)
    .map(([id, title]) => '<li><a href="' + sectionUrl(id) + '"' +
      (id === current ? ' aria-current="page"' : '') + '>' + escape(title) + '</a></li>').join('') + '</ul></nav>';
}

async function emitSection(route, id, body, title = content.sections[id]) {
  await emit(route, title, '<section class="wrap sveden-view"><h1>Сведения об образовательной организации</h1>' +
    '<div class="sveden-layout">' + sectionNav(id) + '<div><section class="sveden-panel"><h2>' + escape(title) +
    '</h2>' + body + '</section></div></div></section>');
}

for (const id of Object.keys(content.sections)) {
  let body = ['common', 'managers'].includes(id) ? await page('official-' + id) : '';
  body += paragraphs(content.officialSections[id]);
  if (id === 'employees') {
    for (const teacher of teachers.values()) {
      body += profiles.get(teacher.id) + '<p>' + anchor(profileUrl(teacher.id), 'Открыть профиль') + '</p>';
    }
  }
  if (id === 'education') {
    for (const program of content.officialPrograms) {
      body += '<h3>' + escape(program.title) + '</h3><ul>' + program.documentIds.map(documentId => {
        if (!documents.has(documentId)) throw new Error('Документ программы не найден: ' + documentId);
        return '<li>' + anchor(documentUrl(documentId), documents.get(documentId).title) + '</li>';
      }).join('') + '</ul>';
    }
  }
  for (const document of documents.values()) {
    if (!document.sections.includes(id)) continue;
    body += '<p>' + anchor(documentUrl(document.id), document.title) +
      [document.date, document.number].filter(Boolean).map(value => ' · ' + escape(value)).join('') +
      (document.signature ? ' · ' + anchor('/documents/' + document.id + '.sig', 'Электронная подпись') : '') + '</p>';
  }
  await emitSection(sectionUrl(id), id, body);
  if (id === 'common') await emitSection('/sveden/', id, body);
}
for (const teacher of teachers.values()) {
  await emitSection(profileUrl(teacher.id), 'employees', profiles.get(teacher.id), 'Профиль преподавателя');
}

if (!release) await emit('/apply/', 'Узнать о наборе', '<section class="wrap section"><h1>Узнать о наборе</h1>' +
  (offline ? '<p>В этом просмотре форму можно заполнить. Отправка доступна в серверном предпросмотре.</p>' :
    '<p>Тестовая форма. Используйте вымышленные контакты.</p>') + '<form id="application">' +
  '<label>Программа<select name="course" required><option value="">Выберите программу</option>' +
  content.courses.map(course => '<option value="' + course.id + '">' + escape(course.title) + '</option>').join('') +
  '</select></label><label>Имя<input name="name" required maxlength="100"></label>' +
  '<label>Электронная почта<input type="email" name="email" required maxlength="254"></label>' +
  '<button class="button"' + (offline ? ' disabled' : '') + '>Отправить тестовую заявку</button><p role="status"></p></form></section>' +
  '<script src="/form.js" defer></script>');

await cp(join(root, 'content/assets'), join(output, 'assets'), { recursive: true });
if (!release) await cp(join(root, 'src/form.js'), join(output, 'form.js'));
const css = await readFile(join(root, 'src/site.css'), 'utf8');
await writeFile(join(output, 'site.css'), offline ? css.replaceAll('url(/assets/', 'url(assets/') : css);
await mkdir(join(output, 'documents'), { recursive: true });
for (const document of documents.values()) {
  for (const ext of document.signature ? ['pdf', 'sig'] : ['pdf']) {
    await cp(join(root, 'content/documents', document.id + '.' + ext), join(output, 'documents', document.id + '.' + ext));
  }
}
