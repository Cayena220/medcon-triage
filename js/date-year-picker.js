(function(){
  const months=['January','February','March','April','May','June','July','August','September','October','November','December'];
  const weekdays=['Su','Mo','Tu','We','Th','Fr','Sa'];
  const controlsByInput=new WeakMap();

  function addOption(select,value,label){
    const option=document.createElement('option');
    option.value=value;
    option.textContent=label;
    select.appendChild(option);
  }

  function readDate(value){
    const match=/^(\d{4})-(\d{2})-(\d{2})$/.exec(value||'');
    if(!match)return null;
    const year=Number(match[1]),month=Number(match[2]),day=Number(match[3]);
    const check=new Date(Date.UTC(year,month-1,day));
    if(check.getUTCFullYear()!==year||check.getUTCMonth()!==month-1||check.getUTCDate()!==day)return null;
    return {year,month,day};
  }

  function buildPicker(input){
    const wrapper=Array.from(document.querySelectorAll('[data-date-controls]'))
      .find((element)=>element.dataset.dateControls===input.id);
    if(!wrapper)return;

    const minDate=input.dataset.minDate||'1900-01-01';
    const maxDate=input.dataset.maxDate||new Date().toISOString().slice(0,10);
    const minYear=Number(minDate.slice(0,4));
    const maxYear=Number(maxDate.slice(0,4));
    const trigger=document.createElement('button');
    trigger.id=input.id+'_trigger';
    trigger.type='button';
    trigger.className='date-picker-trigger';
    trigger.setAttribute('aria-haspopup','dialog');
    trigger.setAttribute('aria-expanded','false');
    trigger.setAttribute('aria-controls',input.id+'_panel');
    const triggerText=document.createElement('span');
    const triggerIcon=document.createElement('span');
    triggerIcon.className='date-picker-icon';
    triggerIcon.setAttribute('aria-hidden','true');
    trigger.append(triggerText,triggerIcon);

    const panel=document.createElement('div');
    panel.id=input.id+'_panel';
    panel.className='date-picker-panel';
    panel.setAttribute('role','dialog');
    panel.setAttribute('aria-label','Choose date');
    panel.hidden=true;

    const header=document.createElement('div');
    header.className='date-picker-header';
    const previous=document.createElement('button');
    previous.type='button';
    previous.className='date-picker-nav';
    previous.setAttribute('aria-label','Previous month');
    previous.textContent='‹';
    const month=document.createElement('select');
    month.className='date-picker-month';
    month.setAttribute('aria-label','Month');
    months.forEach((name,index)=>addOption(month,String(index+1).padStart(2,'0'),name));
    const year=document.createElement('button');
    year.type='button';
    year.className='date-picker-year';
    const next=document.createElement('button');
    next.type='button';
    next.className='date-picker-nav';
    next.setAttribute('aria-label','Next month');
    next.textContent='›';
    header.append(previous,month,year,next);

    const weekdaysRow=document.createElement('div');
    weekdaysRow.className='date-picker-weekdays';
    weekdays.forEach((name)=>{
      const label=document.createElement('span');
      label.textContent=name;
      weekdaysRow.appendChild(label);
    });
    const days=document.createElement('div');
    days.className='date-picker-days';
    const yearPanel=document.createElement('div');
    yearPanel.className='date-picker-years';
    yearPanel.hidden=true;
    const decadeHeader=document.createElement('div');
    decadeHeader.className='date-picker-decade-header';
    const decadeLabel=document.createElement('strong');
    decadeLabel.setAttribute('aria-live','polite');
    function decadeButton(label,text){
      const button=document.createElement('button');
      button.type='button';
      button.className='date-picker-nav';
      button.setAttribute('aria-label',label);
      button.textContent=text;
      return button;
    }
    const previousDecade=decadeButton('Previous decade','‹');
    const nextDecade=decadeButton('Next decade','›');
    decadeHeader.append(previousDecade,decadeLabel,nextDecade);
    const years=document.createElement('div');
    years.className='date-picker-year-grid';
    yearPanel.append(decadeHeader,years);
    panel.append(header,weekdaysRow,days,yearPanel);
    wrapper.classList.add('date-picker');
    wrapper.replaceChildren(trigger,panel);
    if(!input.isConnected)wrapper.appendChild(input);

    const maxParsed=readDate(maxDate);
    let viewYear=maxParsed?maxParsed.year:maxYear;
    let viewMonth=maxParsed?maxParsed.month:1;
    let decadeStart;

    function positionPanel(){
      if(panel.hidden)return;
      const triggerRect=trigger.getBoundingClientRect();
      const panelRect=panel.getBoundingClientRect();
      const margin=8;
      const gap=5;
      const left=Math.max(margin,Math.min(triggerRect.left,window.innerWidth-panelRect.width-margin));
      const spaceBelow=window.innerHeight-triggerRect.bottom-margin-gap;
      const spaceAbove=triggerRect.top-margin-gap;
      const top=panelRect.height<=spaceBelow||spaceBelow>=spaceAbove
        ?triggerRect.bottom+gap
        :triggerRect.top-panelRect.height-gap;
      panel.style.left=left+'px';
      panel.style.top=Math.max(margin,Math.min(top,window.innerHeight-panelRect.height-margin))+'px';
    }

    function monthIndex(yearValue,monthValue){
      return yearValue*12+monthValue-1;
    }

    function syncTrigger(){
      const selected=readDate(input.value);
      triggerText.textContent=selected
        ?String(selected.month).padStart(2,'0')+'/'+String(selected.day).padStart(2,'0')+'/'+selected.year
        :'Select date';
      trigger.classList.toggle('has-value',Boolean(selected));
    }

    function renderCalendar(){
      month.value=String(viewMonth).padStart(2,'0');
      year.textContent=String(viewYear);
      year.setAttribute('aria-label','Choose year, currently '+viewYear);
      const minIndex=monthIndex(minYear,Number(minDate.slice(5,7)));
      const maxIndex=monthIndex(maxYear,Number(maxDate.slice(5,7)));
      for(const option of month.options){
        const index=monthIndex(viewYear,Number(option.value));
        option.disabled=index<minIndex||index>maxIndex;
      }
      days.replaceChildren();
      const firstWeekday=new Date(Date.UTC(viewYear,viewMonth-1,1)).getUTCDay();
      const daysInMonth=new Date(Date.UTC(viewYear,viewMonth,0)).getUTCDate();
      for(let blank=0;blank<firstWeekday;blank++){
        const spacer=document.createElement('span');
        spacer.className='date-picker-spacer';
        spacer.setAttribute('aria-hidden','true');
        days.appendChild(spacer);
      }
      const selected=input.value;
      for(let current=1;current<=daysInMonth;current++){
        const dayValue=String(current).padStart(2,'0');
        const monthValue=String(viewMonth).padStart(2,'0');
        const candidate=String(viewYear)+'-'+monthValue+'-'+dayValue;
        const button=document.createElement('button');
        button.type='button';
        button.className='date-picker-day';
        button.textContent=String(current);
        button.setAttribute('aria-label',months[viewMonth-1]+' '+current+', '+viewYear);
        button.setAttribute('aria-pressed',String(candidate===selected));
        if(candidate===selected)button.classList.add('is-selected');
        button.disabled=input.disabled||candidate<minDate||candidate>maxDate;
        button.addEventListener('click',()=>{
          input.value=candidate;
          syncTrigger();
          closePicker();
          input.dispatchEvent(new Event('input',{bubbles:true}));
          input.dispatchEvent(new Event('change',{bubbles:true}));
          trigger.focus();
        });
        days.appendChild(button);
      }
      const currentIndex=monthIndex(viewYear,viewMonth);
      previous.disabled=currentIndex<=monthIndex(minYear,Number(minDate.slice(5,7)));
      next.disabled=currentIndex>=monthIndex(maxYear,Number(maxDate.slice(5,7)));
      positionPanel();
    }

    function showCalendar(){
      yearPanel.hidden=true;
      header.hidden=false;
      weekdaysRow.hidden=false;
      days.hidden=false;
      renderCalendar();
    }

    function renderDecade(){
      decadeLabel.textContent=decadeStart+' – '+(decadeStart+9);
      previousDecade.disabled=decadeStart<=minYear;
      nextDecade.disabled=decadeStart+10>maxYear;
      years.replaceChildren();
      for(let current=decadeStart;current<decadeStart+10;current++){
        const button=document.createElement('button');
        button.type='button';
        button.className='date-picker-day';
        button.textContent=String(current);
        button.disabled=current<minYear||current>maxYear;
        button.setAttribute('aria-pressed',String(current===viewYear));
        if(current===viewYear)button.classList.add('is-selected');
        button.addEventListener('click',()=>{
          viewYear=current;
          if(current===minYear)viewMonth=Math.max(viewMonth,Number(minDate.slice(5,7)));
          if(current===maxYear)viewMonth=Math.min(viewMonth,Number(maxDate.slice(5,7)));
          showCalendar();
          month.focus();
        });
        years.appendChild(button);
      }
      positionPanel();
    }

    function showYears(){
      decadeStart=Math.floor(viewYear/10)*10;
      header.hidden=true;
      weekdaysRow.hidden=true;
      days.hidden=true;
      yearPanel.hidden=false;
      renderDecade();
      years.querySelector('.is-selected')?.focus();
    }

    function changeDecade(amount,oppositeArrow){
      decadeStart+=amount;
      renderDecade();
      if(document.activeElement.disabled)oppositeArrow.focus();
    }

    function closePicker(){
      panel.hidden=true;
      trigger.setAttribute('aria-expanded','false');
    }

    function changeMonth(amount){
      const date=new Date(Date.UTC(viewYear,viewMonth-1+amount,1));
      viewYear=date.getUTCFullYear();
      viewMonth=date.getUTCMonth()+1;
      renderCalendar();
    }

    trigger.addEventListener('click',()=>{
      const open=panel.hidden;
      panel.hidden=!open;
      trigger.setAttribute('aria-expanded',String(open));
      if(open){
        if(input.name==='date_of_birth'&&!readDate(input.value))showYears();
        else showCalendar();
      }
    });
    previous.addEventListener('click',()=>changeMonth(-1));
    next.addEventListener('click',()=>changeMonth(1));
    month.addEventListener('change',()=>{
      viewMonth=Number(month.value);
      renderCalendar();
    });
    year.addEventListener('click',showYears);
    previousDecade.addEventListener('click',()=>changeDecade(-10,nextDecade));
    nextDecade.addEventListener('click',()=>changeDecade(10,previousDecade));
    document.addEventListener('click',(event)=>{
      if(!wrapper.contains(event.target))closePicker();
    });
    document.addEventListener('keydown',(event)=>{
      if(event.key==='Escape'&&!panel.hidden){
        closePicker();
        trigger.focus();
      }
    });
    window.addEventListener('resize',positionPanel);
    document.addEventListener('scroll',positionPanel,true);
    input.addEventListener('input',()=>{
      const selected=readDate(input.value);
      if(selected){viewYear=selected.year;viewMonth=selected.month;}
      syncTrigger();
      renderCalendar();
    });
    input.addEventListener('change',()=>{
      const selected=readDate(input.value);
      if(selected){viewYear=selected.year;viewMonth=selected.month;}
      syncTrigger();
      renderCalendar();
    });
    if(input.form){
      input.form.addEventListener('reset',()=>{
        window.setTimeout(()=>{
          const resetDate=readDate(input.value);
          if(resetDate){viewYear=resetDate.year;viewMonth=resetDate.month;}
          else if(maxParsed){viewYear=maxParsed.year;viewMonth=maxParsed.month;}
          closePicker();
          syncTrigger();
          renderCalendar();
        },0);
      });
    }

    const selected=readDate(input.value);
    if(selected){viewYear=selected.year;viewMonth=selected.month;}
    syncTrigger();
    renderCalendar();
    controlsByInput.set(input,{trigger,previous,next,month,year,renderCalendar,closePicker});
    if(input.form){
      input.form.addEventListener('submit',(event)=>{
        if(input.dataset.dateRequired==='true'&&!readDate(input.value)){
          event.preventDefault();
          trigger.focus();
          if(typeof window.showSnackbar==='function')window.showSnackbar('Select a complete date.','warning');
        }
      });
    }
  }

  document.querySelectorAll('input[type="date"]').forEach((input)=>{
    const hidden=document.createElement('input');
    hidden.type='hidden';
    for(const attribute of input.attributes){
      if(attribute.name==='type'||attribute.name==='value'||attribute.name==='class'||attribute.name==='style')continue;
      hidden.setAttribute(attribute.name,attribute.value);
    }
    hidden.value=input.value;
    hidden.dataset.minDate=input.dataset.minDate||'1900-01-01';
    hidden.dataset.maxDate=input.dataset.maxDate||new Date().toISOString().slice(0,10);
    hidden.dataset.dateRequired=input.required?'true':(input.dataset.dateRequired||'false');
    if(!hidden.id){
      hidden.id='date_picker_'+Math.random().toString(36).slice(2);
    }
    const wrapper=document.createElement('span');
    wrapper.dataset.dateControls=hidden.id;
    wrapper.appendChild(hidden);
    input.replaceWith(wrapper);
  });

  document.querySelectorAll('input[type="hidden"][data-date-picker], input[type="hidden"][data-date-required]').forEach(buildPicker);
  document.querySelectorAll('input[type="hidden"][data-min-date][data-max-date]').forEach((input)=>{
    if(!controlsByInput.has(input))buildPicker(input);
  });

  window.setDatePickerDisabled=function(input,disabled){
    const controls=input&&controlsByInput.get(input);
    if(!controls)return;
    [controls.trigger,controls.previous,controls.next,controls.month,controls.year]
      .forEach((control)=>{control.disabled=disabled;});
    controls.closePicker();
    input.disabled=disabled;
    controls.renderCalendar();
  };
  window.getDatePickerFocusElement=function(input){
    return input&&controlsByInput.get(input)?.trigger||input;
  };
})();
