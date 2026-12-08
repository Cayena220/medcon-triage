document.querySelectorAll('input[type="password"]').forEach((input)=>{
  const wrapper=document.createElement('span');
  wrapper.className='password-toggle-wrap';
  wrapper.style.cssText='display:flex;align-items:stretch;width:100%;max-width:100%;vertical-align:middle';
  const originalWidth=input.style.width;
  wrapper.style.width=originalWidth?originalWidth:'100%';
  input.parentNode.insertBefore(wrapper,input);
  wrapper.appendChild(input);
  input.style.width='auto';
  input.style.flex='1 1 auto';
  input.style.minWidth='0';
  input.style.paddingRight='';

  const button=document.createElement('button');
  button.type='button';
  button.className='password-toggle-button';
  button.setAttribute('aria-label','Show password');
  button.setAttribute('aria-pressed','false');
  button.style.cssText='flex:0 0 44px;border:0;background:transparent;font:inherit;cursor:pointer;padding:0;display:inline-flex;align-items:center;justify-content:center;align-self:stretch;';

  const eyeOpen = `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" style="width:22px;height:22px;display:block;stroke:currentColor;fill:none;stroke-width:3;stroke-linecap:round;stroke-linejoin:round;">
      <path d="M2 12c2.5-4.2 5.9-6 10-6s7.5 1.8 10 6c-2.5 4.2-5.9 6-10 6s-7.5-1.8-10-6Z"></path>
      <circle cx="12" cy="12" r="3.1" fill="currentColor" stroke="none"></circle>
    </svg>
  `;

  const eyeClosed = `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" style="width:22px;height:22px;display:block;stroke:currentColor;fill:none;stroke-width:3;stroke-linecap:round;stroke-linejoin:round;">
      <path d="M2 12c2.5-4.2 5.9-6 10-6s7.5 1.8 10 6c-2.5 4.2-5.9 6-10 6s-7.5-1.8-10-6Z"></path>
      <path d="M4 4L20 20"></path>
    </svg>
  `;

  button.innerHTML = eyeOpen;

  button.addEventListener('click',()=>{
    const reveal=input.type==='password';
    input.type=reveal?'text':'password';
    button.innerHTML = reveal ? eyeClosed : eyeOpen;
    button.setAttribute('aria-label',reveal?'Hide password':'Show password');
    button.setAttribute('aria-pressed',reveal?'true':'false');
  });

  wrapper.appendChild(button);
});
