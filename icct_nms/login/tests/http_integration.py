"""Deployment smoke test for the project VM; temporary account is removed in finally.
Run with python3 icct_nms/login/tests/http_integration.py after deployment.
"""
import subprocess,json,urllib.request,urllib.parse,urllib.error,http.cookiejar,re,html
php='''<?php
set_exception_handler(function($e){fwrite(STDERR,$e->getMessage());exit(1);});
chdir('/var/www/html/cacti'); require 'include/cli_check.php';
$password='Qa!'.bin2hex(random_bytes(16)).'9';
$name='loginqa'.bin2hex(random_bytes(6));
$id=sql_save(['id'=>0,'username'=>$name,'full_name'=>'Temporary login test','password'=>password_hash($password,PASSWORD_DEFAULT),'realm'=>0,'enabled'=>'on','login_opts'=>5,'must_change_password'=>'','password_change'=>'on','lastchange'=>time()], 'user_auth');
if (!$id) throw new RuntimeException('Fixture creation failed');
db_execute_prepared("INSERT INTO user_auth_realm (realm_id,user_id) SELECT id+100,? FROM plugin_realms WHERE plugin='icct_nms' AND (FIND_IN_SET('topology.php',file) OR file='icct_permission_dashboard_view.php')",[$id]);
echo json_encode(['id'=>$id,'username'=>$name,'password'=>$password]);
'''
def ssh(code):
 return subprocess.run(['ssh','cacti-rhel9','sudo php'],input=code,text=True,capture_output=True,check=True).stdout
fixture=json.loads(ssh(php))
base='http://127.0.0.1:8080/cacti/'
jar=http.cookiejar.CookieJar()
opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
def get(path):return opener.open(base+path)
def post(fields):
 return opener.open(base+'plugins/icct_nms/login/controllers/login.php', urllib.parse.urlencode(fields).encode())
def token(body):return html.unescape(re.search(r'name=[\'"]__csrf_magic[\'"] value=[\'"]([^\'"]+)',body)[1])
try:
 r=get('index.php');body=r.read().decode()
 assert r.status==200 and 'Your network.' in body and 'login/controllers/login.php' in r.url
 print('PASS Main Cacti entry opens plugin login')
 try:
  bad=post({'action':'login','login_username':fixture['username'],'login_password':fixture['password'],'__csrf_magic':'invalid'})
  assert 'dashboard/controllers/topology.php' not in bad.url
  assert 'security token expired or was invalid' in bad.read().decode() or bad.status==403
 except urllib.error.HTTPError as error:
  assert error.code==403
 print('PASS Invalid CSRF token prevents login')
 r=get('plugins/icct_nms/login/controllers/login.php');body=r.read().decode()
 r=post({'__csrf_magic':token(body),'action':'login','login_username':fixture['username'],'login_password':'deliberately-invalid'})
 body=r.read().decode()
 assert 'role="alert"' in body and 'login_password' in body
 print('PASS Native invalid-password error displayed')

 for username,password,label in [('', '', 'empty credentials'),(fixture['username'],'','empty password'),('missingqa'+fixture['username'],fixture['password'],'unknown user'),('<script>alert(1)</script>','invalid','HTML in username')]:
  r=post({'__csrf_magic':token(body),'action':'login','login_username':username,'login_password':password});body=r.read().decode()
  assert 'dashboard/controllers/topology.php' not in r.url and 'role="alert"' in body, label
  assert '<script>alert(1)</script>' not in body
  print('PASS Reject '+label+' with escaped error form')
 def set_account(sql):
  ssh("<?php chdir('/var/www/html/cacti'); require 'include/cli_check.php'; db_execute_prepared("+json.dumps(sql)+",["+str(fixture['id'])+"]);")
 for setting,label in [("enabled=''",'disabled'),("enabled='on',locked='on',lastfail=UNIX_TIMESTAMP()",'locked')]:
  set_account('UPDATE user_auth SET '+setting+' WHERE id=?')
  r=post({'__csrf_magic':token(body),'action':'login','login_username':fixture['username'],'login_password':fixture['password']});body=r.read().decode()
  assert 'dashboard/controllers/topology.php' not in r.url, label+' account authenticated'
  print('PASS Reject '+label+' account')
  set_account("UPDATE user_auth SET enabled='on',locked='',failed_attempts=0 WHERE id=?")
 r=post({'__csrf_magic':token(body),'action':'login','login_username':fixture['username'],'login_password':fixture['password']})
 body=r.read().decode()
 assert 'dashboard/controllers/topology.php' in r.url and r.status==200, r.url
 print('PASS Native sign-in opens authorized plugin dashboard')
 r=get('plugins/icct_nms/login/controllers/login.php')
 assert 'dashboard/controllers/topology.php' in r.url
 print('PASS Signed-in login visits redirect without a loop')
 r=get('logout.php');body=r.read().decode()
 assert 'You’re signed out' in body and 'Back to Login' in body
 print('PASS Logout displays plugin confirmation and login button')
 for action,message in [('timeout','Your session expired'),('disabled','Your account has been suspended'),('remote','data collector change')]:
  r=get('logout.php?action='+action);body=r.read().decode()
  assert message in body and 'Back to Login' in body
  print('PASS Logout reason: '+action)
 r=get('plugins/icct_nms/login/controllers/login.php');assert 'Sign in' in r.read().decode()
 print('PASS Back to Login destination shows sign-in form')
 r=get('index.php');assert 'Sign in' in r.read().decode()
 print('PASS Logout returns to plugin sign-in flow')
finally:
 ssh('''<?php chdir('/var/www/html/cacti'); require 'include/cli_check.php'; $id='''+str(fixture['id'])+'''; foreach(['user_auth_realm','user_auth_cache','settings_user','sessions'] as $table) db_execute_prepared("DELETE FROM $table WHERE user_id=?",[$id]); db_execute_prepared('DELETE FROM user_auth WHERE id=?',[$id]);''')
