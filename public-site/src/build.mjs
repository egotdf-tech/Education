import { readFile, mkdir, writeFile, cp, readdir } from 'node:fs/promises';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const output = resolve(process.argv[2] ?? join(root, 'dist'));
await mkdir(output, { recursive: true });
if ((await readdir(output)).length) throw new Error('Для сборки укажите пустой каталог');
const content = JSON.parse(await readFile(process.env.BRIDGE_CONTENT ?? join(root, 'content/site.json'), 'utf8'));
const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
})[char]);
const paragraphs = (values = []) => values.map(value => '<p>' + escape(value) + '</p>').join('');
const link = (href, label) => '<a href="' + escape(href) + '">' + escape(label) + '</a>';
const courseUrl = course => '/courses/' + course.id + '/';
const profileUrl = teacher => '/sveden/employees/' + teacher.id + '/';
const sectionUrl = id => '/sveden/' + id + '/';
const price = course => course.price == null
  ? 'Стоимость уточняется'
  : new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB', maximumFractionDigits: 2 }).format(course.price);
const heading = title => '<h1>' + escape(title) + '</h1>';
const teachersFor = id => content.teachers.filter(teacher => content.teachingAssignments.some(
  assignment => assignment.courseId === id && assignment.teacherId === teacher.id
));
const sectionNav = '<nav aria-label="Подразделы"><ul>' + Object.entries(content.sections)
  .map(([id, title]) => '<li>' + link(sectionUrl(id), title) + '</li>').join('') + '</ul></nav>';

for (const records of [content.directions, content.courses, content.teachers, content.documents]) {
  const ids = records.map(record => record.id);
  if (new Set(ids).size !== ids.length || ids.some(id => typeof id !== 'string' || !/^[a-z0-9][a-z0-9-]*$/.test(id))) {
    throw new Error('В модели контента найдены неверные или повторяющиеся идентификаторы');
  }
}
for (const course of content.courses) {
  if (!content.directions.some(direction => direction.id === course.directionId)) throw new Error('Курс без направления: ' + course.id);
}
for (const { courseId, teacherId } of content.teachingAssignments) {
  if (!content.courses.some(course => course.id === courseId) || !content.teachers.some(teacher => teacher.id === teacherId)) {
    throw new Error('Неверная связь программы и преподавателя');
  }
}

async function emit(route, title, body) {
  const target = join(output, route, 'index.html');
  await mkdir(dirname(target), { recursive: true });
  await writeFile(target, '<!doctype html><html lang="ru"><head><meta charset="utf-8">' +
    '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">' +
    '<title>' + escape(title) + ' · Бридж</title><link rel="stylesheet" href="/site.css"></head><body>' +
    '<header><div class="frame"><nav aria-label="Основное меню">' + link('/', 'Бридж') + link('/courses/', 'Каталог') +
    link('/sveden/', 'Сведения об образовательной организации') + link(content.studentPortal, 'Личный кабинет') +
    '</nav></div></header><main class="frame">' + body + '</main><footer><div class="frame">' +
    escape(content.organization) + (content.details.phone ? ' · ' + escape(content.details.phone) : '') +
    '</div></footer></body></html>');
}

await emit('/', 'Главная', heading(content.organization) + paragraphs(content.home?.intro) +
  '<p>' + link('/courses/', 'Каталог программ') + '</p>' +
  content.directions.map(direction => '<p>' + link('/courses/#' + direction.id, direction.title) + '</p>').join('') +
  paragraphs(content.home?.teaching));
await emit('/courses/', 'Каталог программ', heading('Каталог программ') +
  (content.courses.length ? content.directions.map(direction => '<section id="' + direction.id + '"><h2>' +
    escape(direction.title) + '</h2><ul>' + content.courses.filter(course => course.directionId === direction.id)
      .map(course => '<li>' + link(courseUrl(course), course.title) + ' · ' + escape(course.hours) +
        ' ак. ч. · ' + escape(price(course)) + '</li>').join('') + '</ul></section>').join('')
    : '<p>Для предпросмотра каталога нужен утверждённый макет с программами.</p>'));
for (const course of content.courses) {
  await emit(courseUrl(course), course.title, heading(course.title) +
    '<p>' + link('/courses/#' + course.directionId, 'К направлению в каталоге') + '</p>' +
    paragraphs(course.description) +
    (course.lessons?.length ? '<details><summary>Программа по занятиям</summary><ol>' +
      course.lessons.map(lesson => '<li>' + escape(lesson) + '</li>').join('') + '</ol></details>' : '') +
    (teachersFor(course.id).length ? '<h2>Преподаватели</h2><ul>' +
      teachersFor(course.id).map(teacher => '<li>' + link(profileUrl(teacher), teacher.name) + '</li>').join('') + '</ul>' : '') +
    '<p>' + escape(price(course)) + ' · ' + link('/apply/?course=' + course.id, 'Узнать о наборе') + '</p>');
}
for (const teacher of content.teachers) {
  const assignments = content.teachingAssignments.filter(item => item.teacherId === teacher.id);
  await emit(profileUrl(teacher), teacher.name, heading(teacher.name) +
    (teacher.photo ? '<img src="' + escape(teacher.photo) + '" alt="' + escape(teacher.name) + '">' : '') +
    paragraphs(teacher.education) + paragraphs(teacher.experience) +
    paragraphs([teacher.degree, teacher.academicTitle].filter(Boolean)) +
    '<ul>' + assignments.map(item => {
      const course = content.courses.find(record => record.id === item.courseId);
      return '<li>' + link(courseUrl(course), course.title) + paragraphs(item.disciplines) + paragraphs(item.modules) + '</li>';
    }).join('') + '</ul>');
}

function documentsFor(id) {
  return '<ul>' + content.documents.filter(document => document.section === id).map(document =>
    '<li>' + link('/documents/' + document.id + '.pdf', document.title) +
    escape([document.date, document.number].filter(Boolean).map(value => ' · ' + value).join('')) +
    (document.signature ? ' · ' + link('/documents/' + document.id + '.sig', 'Электронная подпись') : '') + '</li>'
  ).join('') + '</ul>';
}
async function emitSection(route, id) {
  const title = content.sections[id];
  const programList = content.officialPrograms.map(program => '<li>' + escape(program.title) +
    '<ul>' + program.documentIds.map(documentId => {
      const document = content.documents.find(record => record.id === documentId);
      if (!document) throw new Error('Документ программы не найден: ' + documentId);
      return '<li>' + link('/documents/' + document.id + '.pdf', document.title) + '</li>';
    }).join('') + '</ul></li>').join('');
  await emit(route, title, heading(title) + '<div class="columns">' + sectionNav + '<div>' +
    paragraphs(content.officialSections[id]) +
    (id === 'common' ? '<dl>' + Object.entries(content.details).map(([field, value]) => '<dt>' +
      escape(field === 'phone' ? 'Телефон' : field) + '</dt><dd>' + escape(value) + '</dd>').join('') + '</dl>' : '') +
    (id === 'employees' ? '<ul>' + content.teachers.map(teacher =>
      '<li>' + link(profileUrl(teacher), teacher.name) + '<ul>' + content.courses
        .filter(course => teachersFor(course.id).includes(teacher))
        .map(course => '<li>' + link(courseUrl(course), course.title) + '</li>').join('') + '</ul></li>'
    ).join('') + '</ul>' : '') +
    (id === 'education' ? '<ul>' + programList + '</ul>' : '') + documentsFor(id) + '</div></div>');
}
await emitSection('/sveden/', 'common');
for (const id of Object.keys(content.sections)) await emitSection(sectionUrl(id), id);

await emit('/apply/', 'Узнать о наборе', heading('Узнать о наборе') +
  '<p>Тестовая форма. Используйте вымышленные контакты.</p><form id="application">' +
  '<label>Программа<select name="course" required><option value="">Выберите программу</option>' +
  content.courses.map(course => '<option value="' + course.id + '">' + escape(course.title) + '</option>').join('') +
  '</select></label><label>Имя<input name="name" required maxlength="100"></label>' +
  '<label>Электронная почта<input type="email" name="email" required maxlength="254"></label>' +
  '<button>Отправить тестовую заявку</button><p role="status"></p></form><script src="/form.js" defer></script>');
const assets = join(root, 'content/assets');
try {
  await cp(assets, join(output, 'assets'), { recursive: true });
} catch (error) {
  if (error.code !== 'ENOENT') throw error;
}
for (const filename of ['site.css', 'form.js']) await cp(join(root, 'src', filename), join(output, filename));
if (content.documents.length) await mkdir(join(output, 'documents'), { recursive: true });
for (const document of content.documents) {
  for (const ext of document.signature ? ['pdf', 'sig'] : ['pdf']) {
    await cp(join(root, 'content/documents', document.id + '.' + ext), join(output, 'documents', document.id + '.' + ext));
  }
}
