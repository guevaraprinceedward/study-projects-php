
    /* Shared behaviour for the sign-in and register forms. Server-side PHP remains the real validation. */
    (function() {

    var form=document.getElementById('auth'),button=form.querySelector('.submit'),text=button.querySelector('span'),label=text.textContent;

    form.querySelectorAll('.show').forEach(function(toggle) {
        
        var input=document.getElementById(toggle.getAttribute('aria-controls'));
    
        toggle.addEventListener('click',function() {
        
        var reveal=input.type==='password';
    
        input.type=reveal?'text':'password';
    
        toggle.textContent=reveal?'Hide':'Show';
    
        toggle.setAttribute('aria-pressed',String(reveal));
    
        }
    
        );

    }

    );

    var caps=document.getElementById('caps');

    form.querySelectorAll('input[type=password]').forEach(function(input) {

        function check(e) { 
            
            if(e.getModifierState) 
                
                caps.textContent=e.getModifierState('CapsLock')?'Caps Lock is on.':''; 
            
        }

        input.addEventListener('keydown',check);
        input.addEventListener('keyup',check);
        
        input.addEventListener('blur',function() { 
            
            caps.textContent=''; 
        
        }
    
        );

    }

    );

    /* tasang napupuno habang nagta-type */
    var user=form.elements.username,pass=form.elements.password,confirm=form.elements.confirm;
    var meter=document.getElementById('meter'),fill=meter.querySelector('.fill'),cupText=meter.querySelector('small');

    function pour() {
        
        var u=user.value.trim(),p=pass.value.trim(),done;
    
        if(confirm) 
            
            done=((u.length>=3)+(p.length>=6)+(p.length>=6&&confirm.value.trim()===p))/3;
    
        else done=(!!u+!!p)/2;
    
        fill.style.transform='translateY('+(44-done*40)+'px)';
    
        meter.classList.toggle('full',done===1);

        cupText.textContent=done===1?'Ready to sip':Math.round(done*100)+'% poured';

    }

    /* live feedback on the register form; same rules as the PHP (values are trimmed there) */
    function mark(id,input,ok,idle,good,bad) {

        var el=document.getElementById(id),v=input.value.trim();

        el.textContent=!v?idle:(ok?good:bad);
        el.className='hint'+(!v?'':ok?' ok':' bad');

        input.setAttribute('aria-invalid',String(!!v&&!ok));

    }

    var strength=document.getElementById('strength');

    function feedback() {

        pour();

        if(!confirm) 
            
            return;

        mark('userHint',user,user.value.trim().length>=3,'At least 3 characters.','Username length is good.','At least 3 characters.');
        mark('passHint',pass,pass.value.trim().length>=6,'At least 6 characters.','Password length is good.','At least 6 characters.');
        mark('matchHint',confirm,confirm.value.trim()===pass.value.trim(),'Type the same password again.','Passwords match.','Passwords do not match yet.');

        var v=pass.value.trim(),s=0;
        
        if(v) { 
            
            s=1+(v.length>=10)+(/[a-z]/.test(v)&&/[A-Z]/.test(v)||/\d/.test(v)&&/[a-z]/i.test(v))+/[^a-z0-9]/i.test(v); 
            
            if(v.length<6) 
                
                s=1; 
            
        }

        strength.dataset.s=s;
        strength.querySelector('span').textContent=['Strength','Weak','Fair','Good','Strong'][s];

    }

    form.addEventListener('input',feedback);
    
    /* autofill ng browser */
    window.addEventListener('load',function(){ setTimeout(pour,300); });
    
    pour();

    form.addEventListener('submit',function(e) {

        if(button.classList.contains('busy')) { 
            
            e.preventDefault(); 
            
            return; 
        
        }

        button.classList.add('busy');
        button.setAttribute('aria-busy','true');
        
        text.textContent='Please wait';

    }

    );

    window.addEventListener('pageshow',function() {
    
        button.classList.remove('busy');
        button.removeAttribute('aria-busy');

        text.textContent=label;

    }

    );

    var still=matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* bati ayon sa oras */
    var h=new Date().getHours(),greet=document.getElementById('greet');

    if(greet) 
        
        greet.textContent=h<12?'Good morning.':h<18?'Good afternoon.':'Good evening.';

    /* mga slide sa artwork */
    var slides=document.querySelectorAll('.slide'),bars=document.querySelectorAll('.bars button'),now=0;
    
    function go(i) {
        
        now=(i+slides.length)%slides.length;

        slides.forEach(function(s,n) { 
            
            s.classList.toggle('on',n===now); 
        
        }
    
        );

        bars.forEach(function(b,n) { 
            
            b.classList.remove('on'); 
            
            if(n===now) { 
                
                void b.offsetWidth; 
                
                b.classList.add('on'); 
            
            } 
        
        }
    
        );

    }

    bars.forEach(function(b,i) {

        b.addEventListener('click',function(){ go(i); });
        b.addEventListener('animationend',function(){ go(i+1); });

    }

    );

    /* coffee notes */
    var note=document.getElementById('note'),notes=[

        'An espresso shot usually takes about 25 to 30 seconds to pull.',
        'Robusta beans carry roughly twice the caffeine of Arabica.',
        'A flat white is espresso topped with finely textured milk.',
        'Freshly roasted beans taste better after resting for a few days.'

    ],k=0;

    if(note&&!still) 
        
        setInterval(function() {
            
            note.style.opacity=0;
    
            setTimeout(function() { 
                
                k=(k+1)%notes.length; 
                
                note.textContent=notes[k]; 
                note.style.opacity=1; 
            
            },400);

        },7000);

    /* parallax ng artwork */
    var side=document.querySelector('.show-side'),scene=side&&side.querySelector('.scene');

    if(scene&&!still&&matchMedia('(hover:hover)').matches) {

        side.addEventListener('pointermove',function(e) {

            var r=side.getBoundingClientRect(),x=(e.clientX-r.left)/r.width-.5,y=(e.clientY-r.top)/r.height-.5;

            scene.style.transform='scale(1.04) translate('+(-x*12).toFixed(1)+'px,'+(-y*10).toFixed(1)+'px)';

        }
    
        );

        side.addEventListener('pointerleave',function() { 
            
            scene.style.transform=''; 
        
        }
    
        );

    }
    
    }

    )

    ();