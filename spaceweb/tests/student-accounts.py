"""Run after integration.py on the same disposable installation."""
import http.cookiejar
import json
import os
import time
import urllib.error
import urllib.request

BASE = os.environ.get('BRIDGE_TEST_URL', 'http://127.0.0.1:8890')
ADMIN_PASSWORD = 'Test-password-only-4827'


class Client:
 def __init__(self):
  self.csrf = ''
  self.opener = urllib.request.build_opener(
   urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

 def call(self, action, data=None, status=200, csrf=True):
  headers = {'Content-Type': 'application/json'}
  if csrf:
   headers['X-CSRF-Token'] = self.csrf
  req = urllib.request.Request(BASE + '/api.php?action=' + action,
   headers=headers, data=json.dumps(data).encode() if data is not None else None)
  try:
   with self.opener.open(req) as response:
    code, body = response.status, response.read()
  except urllib.error.HTTPError as error:
   code, body = error.code, error.read()
  assert code == status, (action, code, body.decode())
  result = json.loads(body)
  self.csrf = result.get('csrf', self.csrf)
  return result

 def login(self, login, password, status=200):
  self.call('session')
  return self.call('login', {'login': login, 'password': password}, status=status)


admin = Client()
organizer = admin.login('organizer', ADMIN_PASSWORD)['user']['id']
before = admin.call('state')
courses = {c['code']: c['id'] for c in before['courses']}
first, second = courses['PRIVATE-GROUP'], courses['OTHER-GROUP']
now = int(time.time() * 1000)
lesson = admin.call('lesson_save', {
 'course': second, 'title': 'Проверка учётной записи', 'start': now - 7200000,
 'end': now - 3600000, 'teacher': 'Тест', 'homework': 'Ответ',
})['id']

new_account = {'name': 'Тестовый ученик', 'login': 'managed-student', 'password': 'учен1к', 'course': first}
for bad in ['abc12', '123456', 'letters', 'abc12\0', 'a1' + 'x' * 71]:
 admin.call('student_create', {**new_account, 'password': bad}, status=422)
admin.call('student_create', {**new_account, 'course': 'missing'}, status=404)
admin.call('student_create', new_account, status=403, csrf=False)
created = admin.call('student_create', new_account)
student = created['id']
target = {'student': student}
assert created['recovery_code'] and admin.call('state')['profile']['id'] == organizer
admin.call('student_create', {**new_account, 'login': 'MANAGED-STUDENT'}, status=409)
student_client = Client()
student_client.login(new_account['login'], new_account['password'])
assert 'student_accounts' not in student_client.call('state')
assert {c['id'] for c in student_client.call('state')['courses']} == {first}

for action in ['student_create', 'student_enroll', 'student_remove', 'student_password', 'student_delete']:
 student_client.call(action, {**new_account, **target}, status=403)
for action in ['student_enroll', 'student_remove', 'student_password', 'student_delete']:
 admin.call(action, {**new_account, 'student': organizer}, status=404)

for _ in range(2):
 admin.call('student_enroll', {**target, 'course': second})
assert {c['id'] for c in student_client.call('state')['courses']} == {first, second}
student_client.call('homework', {'lesson': lesson, 'answer': 'Исторический ответ'})
student_client.call('feedback', {'lesson': lesson, 'takeaway': 'Исторический отзыв', 'visibility': 'private'})
admin.call('admin_attendance', {**target, 'lesson': lesson, 'format': 'online'})
admin.call('student_remove', {**target, 'course': second})
state = student_client.call('state')
assert {c['id'] for c in state['courses']} == {first}
assert lesson not in state['attendance'] and lesson not in state['homework'] and not any(f['lesson_id'] == lesson for f in state['feedback'])
student_client.call('homework', {'lesson': lesson, 'answer': 'Тест'}, status=403)
admin.call('student_remove', {**target, 'course': first})
assert not student_client.call('state')['courses']
assert any(str(p['id']) == student for p in admin.call('state')['student_accounts'])

admin.call('student_enroll', {**target, 'course': second})
state = student_client.call('state')
assert state['homework'][lesson]['text'] == 'Исторический ответ'
assert state['attendance'][lesson] == 'online' and any(f['lesson_id'] == lesson and f['takeaway'] == 'Исторический отзыв' for f in state['feedback'])

other = Client()
other.login(new_account['login'], new_account['password'])
temporary = admin.call('admin_reset', {**target, 'current_password': ADMIN_PASSWORD})['reset_code']
admin.call('student_password', {**target, 'password': 'next12'})
student_client.call('state', status=401)
other.call('state', status=401)
student_client.login(new_account['login'], new_account['password'], status=401)
student_client.call('recover', {
 'login': new_account['login'], 'password': 'other3', 'recovery_code': temporary,
}, status=422)
student_client.login(new_account['login'], 'next12')

admin.call('student_delete', target)
admin.call('student_delete', target)
student_client.call('state', status=401)
student_client.login(new_account['login'], 'next12', status=401)
admin.call('student_enroll', {**target, 'course': first}, status=404)
after = admin.call('state')
assert not any(str(p['id']) == student for p in after['student_accounts'] + after['students'])
assert any(str(h['user_id']) == student and h['lesson_id'] == lesson for h in after['all_homework'])
assert any(str(f['user_id']) == student and f['lesson_id'] == lesson for f in after['feedback'])
assert before['courses'] == after['courses']
assert before['students'] == after['students']
print('PASS: password rules, accounts, authorization, course access, history, session revocation, deletion')
