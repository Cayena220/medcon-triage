// Poll for new emergency cases while a staff member is signed in.
(function(){
  const role=(document.querySelector('.ur')?.textContent||'').trim().toLowerCase();
  if(!['doctor','admin','superadmin','nurse'].includes(role))return;

  let cursor=null;
  let checking=false;
  const pending=[];
  let activeAlert=null;

  function showNextAlert(){
    if(activeAlert||pending.length===0)return;
    const alert=pending.shift();
    const overlay=document.createElement('div');
    overlay.className='emergency-alert-overlay';
    overlay.setAttribute('role','alertdialog');
    overlay.setAttribute('aria-modal','true');
    overlay.setAttribute('aria-labelledby','globalEmergencyAlertTitle');
    overlay.setAttribute('aria-describedby','globalEmergencyAlertMessage');

    const dialog=document.createElement('div');
    dialog.className='emergency-alert-dialog';
    const symbol=document.createElement('div');
    symbol.className='emergency-alert-symbol';
    symbol.setAttribute('aria-hidden','true');
    symbol.textContent='!';
    const title=document.createElement('h2');
    title.id='globalEmergencyAlertTitle';
    title.textContent='EMERGENCY ALERT';
    const message=document.createElement('p');
    message.id='globalEmergencyAlertMessage';
    message.textContent='Emergency arrival. Proceed directly to the ER; do not call this patient from the regular queue.';
    const actions=document.createElement('div');
    actions.className='emergency-alert-actions';
    const close=document.createElement('button');
    close.type='button';
    close.className='btn b-ghost';
    close.textContent='Acknowledge';
    close.addEventListener('click',closeAlert);
    actions.appendChild(close);

    const recordId=Number(alert.patient_id);
    if(Number.isInteger(recordId)&&recordId>0){
      const link=document.createElement('a');
      link.className='btn b-red';
      link.href='view_record.php?id='+encodeURIComponent(recordId);
      link.textContent='Open patient record';
      actions.appendChild(link);
    }

    dialog.append(symbol,title,message,actions);
    overlay.appendChild(dialog);
    document.body.appendChild(overlay);
    activeAlert=overlay;
    close.focus();
  }

  function closeAlert(){
    if(activeAlert)activeAlert.remove();
    activeAlert=null;
    showNextAlert();
  }

  async function checkForAlerts(){
    if(checking)return;
    checking=true;
    try{
      const query=new URLSearchParams({alerts_only:'1'});
      if(cursor!==null)query.set('since_id',String(cursor));
      const url='api/notify_doctors.php?'+query.toString();
      const response=await fetch(url,{credentials:'same-origin',cache:'no-store'});
      if(!response.ok)throw new Error('Notification service returned '+response.status);
      const data=await response.json();
      if(!data.success)throw new Error(data.error||'Unable to check notifications.');
      cursor=Number(data.since_id)||0;
      (Array.isArray(data.alerts)?data.alerts:[]).forEach((alert)=>{
        if(String(alert.classification||alert.type).toUpperCase()==='EMERGENCY'){
          pending.push(alert);
        }
      });
      showNextAlert();
    }catch(error){
      console.error('Emergency notification check failed:',error);
    }finally{
      checking=false;
    }
  }

  checkForAlerts();
  window.setInterval(checkForAlerts,10000);
})();
