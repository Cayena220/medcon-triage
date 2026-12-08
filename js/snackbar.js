(function(){
  const icons={success:'✓',warning:'!',error:'×',info:'i'};
  let region;

  function getRegion(){
    if(region)return region;
    region=document.createElement('div');
    region.id='snackbarRegion';
    region.className='snackbar-region';
    region.setAttribute('aria-label','Notifications');
    document.body.appendChild(region);
    return region;
  }

  function normalizeType(type){
    if(type==='danger'||type==='e')return 'error';
    if(type==='warn'||type==='warning')return 'warning';
    if(type==='s')return 'success';
    return ['success','error','warning'].includes(type)?type:'info';
  }

  window.showSnackbar=function(message,type='info',duration=6000,placement='bottom-right'){
    const text=String(message||'').trim();
    if(!text)return;
    const tone=normalizeType(type);
    const toast=document.createElement('div');
    toast.className='snackbar '+tone;
    if(placement==='center')toast.classList.add('snackbar-centered');
    toast.setAttribute('role',tone==='error'?'alert':'status');

    const icon=document.createElement('span');
    icon.className='snackbar-icon';
    icon.setAttribute('aria-hidden','true');
    icon.textContent=icons[tone];

    const content=document.createElement('span');
    content.className='snackbar-message';
    content.textContent=text;

    const close=document.createElement('button');
    close.type='button';
    close.className='snackbar-close';
    close.setAttribute('aria-label','Dismiss notification');
    close.textContent='×';

    let timer;
    const dismiss=()=>{
      window.clearTimeout(timer);
      toast.classList.add('is-hiding');
      window.setTimeout(()=>toast.remove(),180);
    };
    close.addEventListener('click',dismiss);
    toast.addEventListener('mouseenter',()=>window.clearTimeout(timer));
    toast.addEventListener('mouseleave',()=>{timer=window.setTimeout(dismiss,duration);});
    toast.append(icon,content,close);
    getRegion().appendChild(toast);
    timer=window.setTimeout(dismiss,duration);
  };

  window.setNextSnackbar=function(message,type='info'){
    try{
      window.sessionStorage.setItem('medcon-next-snackbar',JSON.stringify({message:String(message||''),type:normalizeType(type)}));
      return true;
    }catch(error){
      console.warn('Unable to preserve notification across navigation:',error);
      return false;
    }
  };

  function showExistingFeedback(){
    document.querySelectorAll('[data-snackbar]').forEach((element)=>{
      const message=element.textContent.trim();
      if(message)window.showSnackbar(message,element.dataset.snackbar);
    });
    try{
      const saved=window.sessionStorage.getItem('medcon-next-snackbar');
      if(saved){
        window.sessionStorage.removeItem('medcon-next-snackbar');
        const notification=JSON.parse(saved);
        window.showSnackbar(notification.message,notification.type);
      }
    }catch(error){
      console.warn('Unable to restore notification after navigation:',error);
    }
  }

  if(document.readyState==='loading'){
    document.addEventListener('DOMContentLoaded',showExistingFeedback,{once:true});
  }else{
    showExistingFeedback();
  }
})();
