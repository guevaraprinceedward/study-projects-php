/* Shared behaviour for the sign-in and register forms. Server-side PHP remains the real validation. */
(function(){
 var form=document.getElementById('auth'),button=form.querySelector('.submit'),label=button.textContent;

 form.querySelectorAll('.show').forEach(function(toggle){
  var input=document.getElementById(toggle.getAttribute('aria-controls'));
  toggle.addEventListener('click',function(){
   var reveal=input.type==='password';
   input.type=reveal?'text':'password';
   toggle.textContent=reveal?'Hide':'Show';
   toggle.setAttribute('aria-pressed',String(reveal));
  });
 });

 var caps=document.getElementById('caps');
 form.querySelectorAll('input[type=password]').forEach(function(input){
  function check(e){ if(e.getModifierState) caps.textContent=e.getModifierState('CapsLock')?'Caps Lock is on.':''; }
  input.addEventListener('keydown',check);
  input.addEventListener('keyup',check);
  input.addEventListener('blur',function(){ caps.textContent=''; });
 });

 /* live feedback on the register form; same rules as the PHP (values are trimmed there) */
 var confirm=form.elements.confirm;
 if(confirm){
  var user=form.elements.username,pass=form.elements.password;
  function mark(id,input,ok,idle,good,bad){
   var el=document.getElementById(id),v=input.value.trim();
   el.textContent=!v?idle:(ok?good:bad);
   el.className='hint'+(!v?'':ok?' ok':' bad');
   input.setAttribute('aria-invalid',String(!!v&&!ok));
  }
  form.addEventListener('input',function(){
   mark('userHint',user,user.value.trim().length>=3,'At least 3 characters.','Username length is good.','At least 3 characters.');
   mark('passHint',pass,pass.value.trim().length>=6,'At least 6 characters.','Password length is good.','At least 6 characters.');
   mark('matchHint',confirm,confirm.value.trim()===pass.value.trim(),'Type the same password again.','Passwords match.','Passwords do not match yet.');
  });
 }

 form.addEventListener('submit',function(e){
  if(button.classList.contains('busy')){ e.preventDefault(); return; }
  button.classList.add('busy');
  button.setAttribute('aria-busy','true');
  button.textContent='Please wait';
 });
 window.addEventListener('pageshow',function(){
  button.classList.remove('busy');
  button.removeAttribute('aria-busy');
  button.textContent=label;
 });
})();