// iOPD Triage System v2 — app.js

// Persist the shared light/dark theme preference across pages.
(function(){
  const root=document.documentElement;
  const button=document.getElementById('themeToggle');
  if(!button)return;
  const sync=()=>{
    const light=root.classList.contains('light');
    const action=light?'dark':'light';
    button.setAttribute('aria-label','Switch to '+action+' mode');
    button.setAttribute('title','Switch to '+action+' mode');
    button.setAttribute('aria-pressed',light?'true':'false');
  };
  button.addEventListener('click',()=>{
    const light=root.classList.toggle('light');
    try{localStorage.setItem('medcon-theme',light?'light':'dark');}catch(e){}
    sync();
  });
  sync();
})();

// Keep sign-out confirmation inside the application instead of using a browser prompt.
(function(){
  const trigger=document.getElementById('signOutOpen');
  const dialog=document.getElementById('signOutDialog');
  const cancel=document.getElementById('signOutCancel');
  if(!trigger||!dialog||!cancel)return;
  const confirmLink=dialog.querySelector('a[href]');
  let previousFocus=null;
  const close=()=>{
    dialog.hidden=true;
    document.body.classList.remove('modal-open');
    if(previousFocus)previousFocus.focus();
  };
  trigger.addEventListener('click',()=>{
    previousFocus=document.activeElement;
    dialog.hidden=false;
    document.body.classList.add('modal-open');
    cancel.focus();
  });
  cancel.addEventListener('click',close);
  dialog.addEventListener('click',event=>{
    if(event.target===dialog)close();
  });
  document.addEventListener('keydown',event=>{
    if(dialog.hidden)return;
    if(event.key==='Escape'){
      event.preventDefault();
      close();
    }else if(event.key==='Tab'){
      const first=cancel;
      const last=confirmLink;
      if(event.shiftKey&&document.activeElement===first){
        event.preventDefault();
        last.focus();
      }else if(!event.shiftKey&&document.activeElement===last){
        event.preventDefault();
        first.focus();
      }
    }
  });
})();

// Animate metric numbers
document.addEventListener('DOMContentLoaded',()=>{
  document.querySelectorAll('.met .mn').forEach(el=>{
    const raw=el.textContent.trim();
    const num=parseInt(raw);
    if(isNaN(num)||num===0)return;
    let cur=0; const step=Math.ceil(num/22);
    const tm=setInterval(()=>{
      cur=Math.min(cur+step,num);
      el.textContent=cur+(raw.includes('%')?'%':'');
      if(cur>=num)clearInterval(tm);
    },25);
  });
});
