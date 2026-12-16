"""Exercise only disposable local Docker resources; never use production secrets or volumes.

Run after building local barvel-infra-app:local and barvel-infra-web:local images.
"""
import base64,json,os,secrets,subprocess,tempfile,pathlib,shutil
root=pathlib.Path(__file__).resolve().parents[2]
work=pathlib.Path(tempfile.mkdtemp(prefix='barvel-smoke-'))
name='barvel-smoke-'+secrets.token_hex(4)
network=name+'-proxy'
compose=[]
def run(args,check=True):
 p=subprocess.run(args,cwd=root,text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,timeout=180)
 if p.returncode and check: raise RuntimeError('Command failed: '+repr(args)+'\n'+p.stdout[-9000:])
 return p
try:
 env=work/'app.env'
 env.write_text('\n'.join(['APP_NAME=Barvel','APP_ENV=production','APP_KEY=base64:'+base64.b64encode(secrets.token_bytes(32)).decode(),'APP_DEBUG=false','APP_URL=https://barvel.jcas.tech','TRUSTED_PROXIES=127.0.0.1','DB_CONNECTION=pgsql','DB_HOST=postgres','DB_PORT=5432','DB_DATABASE=barvel_smoke','DB_USERNAME=barvel_smoke','DB_PASSWORD=isolated-smoke-only','CACHE_STORE=database','SESSION_DRIVER=database','SESSION_COOKIE=barvel_session','SESSION_SECURE_COOKIE=true','QUEUE_CONNECTION=database','DB_QUEUE_RETRY_AFTER=90','MAIL_MAILER=array','LOG_CHANNEL=stderr','RECAPTCHA_ENABLED=false'])+'\n')
 env.chmod(0o644)
 password=work/'pg-password';password.write_text('isolated-smoke-only');password.chmod(0o644)
 cfg=work/'compose.env';cfg.write_text('\n'.join(['BARVEL_RELEASE_APP_IMAGE=barvel-infra-app:local','BARVEL_RELEASE_WEB_IMAGE=barvel-infra-web:local','APP_HOST=barvel.jcas.tech','CADDY_TRUSTED_IP=127.0.0.1','BARVEL_ENV_FILE='+str(env),'PG_PASSWORD_FILE='+str(password),'PG_DATABASE=barvel_smoke','PG_USERNAME=barvel_smoke'])+'\n')
 override=work/'override.json'; override.write_text(json.dumps({'networks':{'proxy':{'external':True,'name':network}},'volumes':{v:{'name':name+'-'+v} for v in ['app_storage','maintenance_state','postgres_data']}}))
 compose=['docker','compose','--project-name',name,'--env-file',str(cfg),'-f',str(root/'deploy/compose.production.yml'),'-f',str(override)]
 run(['docker','network','create',network]);run(compose+['config','--quiet'])
 run(compose+['up','-d','--wait','--wait-timeout','90','postgres'])
 print('PASS isolated PostgreSQL healthy',flush=True)
 run(compose+['run','--rm','--no-deps','artisan'])
 print('PASS production-image migrations on disposable database',flush=True)
 run(compose+['up','-d','--wait','--wait-timeout','100','app','web','worker','scheduler'])
 print('PASS app DB health and non-root nginx startup',flush=True)
 for url in ['/up','/login']:
  run(compose+['exec','-T','web','wget','-q','-O','/dev/null','--header=Host: barvel.jcas.tech','http://127.0.0.1'+url])
 print('PASS public HTTP bootstrap and login through nginx/FPM',flush=True)
 run(compose+['run','--rm','--no-deps','artisan','artisan','down'])
 check=run(compose+['exec','-T','web','wget','-S','-O','/dev/null','--header=Host: barvel.jcas.tech','http://127.0.0.1/login'],check=False)
 assert check.returncode!=0 and '503' in check.stdout,check.stdout
 run(compose+['up','-d','--no-deps','--force-recreate','--wait','--wait-timeout','90','app'])
 check=run(compose+['exec','-T','web','wget','-S','-O','/dev/null','--header=Host: barvel.jcas.tech','http://127.0.0.1/login'],check=False)
 assert check.returncode!=0 and '503' in check.stdout,check.stdout
 run(compose+['run','--rm','--no-deps','artisan','artisan','up'])
 run(compose+['up','-d','--wait','--wait-timeout','90','app','web'])
 run(compose+['exec','-T','web','wget','-q','-O','/dev/null','--header=Host: barvel.jcas.tech','http://127.0.0.1/login'])
 print('PASS maintenance across app recreation and recovery',flush=True)
 image=run(['docker','run','--rm','--entrypoint','sh','barvel-infra-app:local','-c','test ! -e .env && test ! -d tests && test ! -d storage/captures && test ! -e app/Http/Controllers/Http && test ! -e bootstrap/cache/config.php && test -d vendor'])
 print('PASS image excludes local secrets/data/test artifacts and includes vendor',flush=True)
 print('SMOKE PASS',flush=True)
except Exception:
 if compose: print(run(compose+['logs','--tail','70','app','web','postgres'],check=False).stdout[-14000:],flush=True)
 raise
finally:
 if compose: print(run(compose+['down','--volumes','--remove-orphans'],check=False).stdout[-2000:],flush=True)
 print(run(['docker','network','rm',network],check=False).stdout[-1000:],flush=True)
 shutil.rmtree(work)
