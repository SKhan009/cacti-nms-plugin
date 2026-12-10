"""Deployment smoke test for the project VM; temporary account is removed in finally.
Run with python3 icct_nms/profile/tests/password_http_integration.py after deployment.
"""
import subprocess,json,urllib.request,urllib.parse,urllib.error,http.cookiejar,re,html
php='''<?php
set_exception_handler(function($e){fwrite(STDERR,$e->getMessage());exit(1);});
chdir('/var/www/html/cacti'); require 'include/cli_check.php';
$password='Qa!'.bin2hex(random_bytes(16)).'9';
$name='loginqa'.bin2hex(random_bytes(6));
$id=sql_save(['id'=>0,'username'=>$name,'full_name'=>'Temporary login test','password'=>password_hash($password,PASSWORD_DEFAULT),'realm'=>0,'enabled'=>'on','login_opts'=>5,'must_change_password'=>'on','password_change'=>'on','lastchange'=>time()], 'user_auth');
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
 r=get('auth_changepassword.php');body=r.read().decode()
 assert 'Sign in' in body and 'Account Security' not in body
 print('PASS Unauthenticated password page requires sign-in')
 r=get('plugins/icct_nms/login/controllers/login.php');body=r.read().decode()
 r=post({'__csrf_magic':token(body),'action':'login','login_username':fixture['username'],'login_password':fixture['password']});r.read()
 r=get('auth_changepassword.php');body=r.read().decode()
 assert 'Account Security' in body and 'id="password-requirements"' in body
 print('PASS Native password URL uses plugin layout')
 assert 'You must change your password before continuing.' in body and '>Cancel</a>' not in body
 r=get('plugins/icct_nms/dashboard/controllers/topology.php');body=r.read().decode()
 assert 'auth_changepassword.php' in r.url
 print('PASS Forced password change cannot be bypassed through dashboard')
 new_password=fixture['password']+'Next2!'
 def change(current,new,confirm):
  global body
  fields={'__csrf_magic':token(body),'action':'changepassword','current_password':current,'password':new,'password_confirm':confirm}
  r=opener.open(base+'auth_changepassword.php',urllib.parse.urlencode(fields).encode());body=r.read().decode();return r

 for current,new,confirm,label in [('',new_password,new_password,'empty current password'),(fixture['password'],'','','empty new password'),(fixture['password'],new_password,'','empty confirmation'),(fixture['password'],'NoNumbersHere!','NoNumbersHere!','missing number'),(fixture['password'],'lowercase123!','lowercase123!','missing uppercase'),(fixture['password'],'NoSpecial123','NoSpecial123','missing special character')]:
  change(current,new,confirm)
  assert 'role="alert"' in body, label
  assert 'value="'+new_password+'"' not in body
  print('PASS Reject '+label+' without echoing secrets')
 try:
  bad=opener.open(base+'auth_changepassword.php',urllib.parse.urlencode({'action':'changepassword','__csrf_magic':'invalid','current_password':fixture['password'],'password':new_password,'password_confirm':new_password}).encode())
  bad_body=bad.read().decode()
  assert 'No password was changed' in bad_body and 'role="alert"' in bad_body
 except urllib.error.HTTPError as error:
  assert error.code==403
 print('PASS Invalid CSRF token prevents password update')
 r=get('auth_changepassword.php');body=r.read().decode()
 change('incorrect',new_password,new_password)
 assert 'current password is not correct' in body
 print('PASS Cacti rejects incorrect current password')
 change(fixture['password'],new_password,new_password+'mismatch')
 assert 'do not match' in body
 print('PASS Cacti rejects mismatched passwords')
 change(fixture['password'],'short','short')
 assert 'role="alert"' in body
 print('PASS Cacti enforces configured complexity')
 change(fixture['password'],fixture['password'],fixture['password'])
 assert 'same as the old password' in body or 'previously entered password' in body
 print('PASS Cacti rejects current password reuse')
 r=change(fixture['password'],new_password,new_password)
 assert 'logout.php' in r.url or 'login/controllers/login.php' in r.url
 r=get('index.php');body=r.read().decode()
 assert 'Sign in' in body
 print('PASS Successful password change signs out the account')
 r=post({'__csrf_magic':token(body),'action':'login','login_username':fixture['username'],'login_password':fixture['password']});body=r.read().decode()
 assert 'role="alert"' in body and 'dashboard/controllers/topology.php' not in r.url
 print('PASS Old password no longer authenticates')
 r=post({'__csrf_magic':token(body),'action':'login','login_username':fixture['username'],'login_password':new_password});r.read()
 assert 'dashboard/controllers/topology.php' in r.url
 print('PASS Updated password authenticates through native login')

finally:
 ssh('''<?php chdir('/var/www/html/cacti'); require 'include/cli_check.php'; $id='''+str(fixture['id'])+'''; foreach(['user_auth_realm','user_auth_cache','settings_user','sessions'] as $table) db_execute_prepared("DELETE FROM $table WHERE user_id=?",[$id]); db_execute_prepared('DELETE FROM user_auth WHERE id=?',[$id]);''')
