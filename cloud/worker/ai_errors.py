"""Log only controlled fields, never user content or authentication data."""
import re, time, random, sys

def describe(exc):
    data=getattr(exc,'details',None)
    error=data.get('error',{}) if isinstance(data,dict) else {}
    if not isinstance(error,dict): error={}
    msg=str(error.get('message',''))
    reason='unknown'
    permission='unknown'
    for detail in error.get('details') or []:
        if not isinstance(detail,dict): continue
        if re.fullmatch('[A-Z_0-9]{2,80}',str(detail.get('reason',''))):
            reason=detail['reason']
        meta=detail.get('metadata') or {}
        if isinstance(meta,dict) and re.fullmatch(r'[a-zA-Z0-9.]{3,100}',str(meta.get('permission',''))):
            permission=meta['permission']
    match=re.search(r"Permission ['\x22]([a-zA-Z0-9.]+)['\x22]",msg,re.I)
    if match: permission=match[1]
    if reason=='unknown':
        for token,label in [('free trial','TRIAL'),('billing','BILLING'),('organization policy','POLICY'),
                            ('not have access','ACCESS'),('not enabled','DISABLED'),('quota','QUOTA'),
                            ('not supported','UNSUPPORTED'),('permission','PERMISSION')]:
            if token in msg.lower(): reason=label; break
    return reason,permission

def call(stage,fn,*args,**kwargs):
    for n in range(2):
        try: return fn(*args,**kwargs)
        except Exception as exc:
            code=getattr(exc,'code',None)
            reason,permission=describe(exc)
            print(f'AI_DIAG stage={stage} code={code} reason={reason} permission={permission} type={type(exc).__name__}',file=sys.stderr,flush=True)
            if n or code not in (429,500,502,503,504): raise
            time.sleep(random.uniform(1,2))
