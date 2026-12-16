(() => {
  'use strict';
  const form=document.querySelector('#pf-form'), role=form.elements.role, topic=form.elements.topic;
  const submit=document.querySelector('#pf-submit'), status=document.querySelector('#pf-status'), desc=form.elements.description;
  const success=document.querySelector('#pf-success'), receipt=document.querySelector('#pf-receipt-id');
  const label=document.querySelector('#pf-submit-label'), spinner=submit.querySelector('.pf-spinner');
  const copyStatus=document.querySelector('#pf-copy-status');
  let schema, busy=false;
  function msg(t,k){status.textContent=t;status.dataset.kind=k;}
  function toggle(name,on){const x=form.elements[name];x.disabled=!on;x.required=on;document.getElementById(name+'-wrap').hidden=!on;if(!on)x.value='';}
  function selected(){return role.value===''?null:schema.roles[Number(role.value)];}
  function refreshOther(){const r=selected();toggle('topicOther',!!r&&topic.value!==''&&r.topics[Number(topic.value)]==='Другое');}
  function refresh(){const r=selected();toggle('roleOther',role.value==='3');topic.replaceChildren(new Option(r?'Выберите тему':'Сначала выберите категорию',''));topic.disabled=!r;if(r)r.topics.forEach((v,i)=>topic.add(new Option(v,String(i))));refreshOther();}
  function resetForm(){form.reset();refresh();document.querySelector('#pf-count').textContent='0 / 4000';msg('','');}
  function focusPanel(panel){panel.focus({preventScroll:true});panel.scrollIntoView({block:'start',behavior:'instant'});}
  function setBusy(value){busy=value;submit.disabled=value||!schema;label.textContent=value?'Отправляем обращение…':'Отправить обратную связь';spinner.hidden=!value;submit.classList.toggle('is-sending',value);form.setAttribute('aria-busy',String(value));}
  function showSuccess(id){resetForm();receipt.textContent=id;copyStatus.textContent='';form.hidden=true;success.hidden=false;focusPanel(success);}
  role.addEventListener('change',refresh);topic.addEventListener('change',refreshOther);
  desc.addEventListener('input',()=>document.querySelector('#pf-count').textContent=desc.value.length+' / 4000');
  document.querySelector('#pf-new').addEventListener('click',()=>{success.hidden=true;form.hidden=false;role.focus({preventScroll:true});form.scrollIntoView({block:'start',behavior:'instant'});});
  document.querySelector('#pf-copy').addEventListener('click',async()=>{try{await navigator.clipboard.writeText(receipt.textContent);copyStatus.textContent='Номер скопирован.';}catch{copyStatus.textContent='Не удалось скопировать автоматически. Выделите номер и скопируйте вручную.';}});
  const releaseNotice=document.querySelector('#pf-release-notice');
  fetch('/api/project-feedback.php',{cache:'no-store',credentials:'same-origin'}).then(r=>{if(!r.ok)throw Error();return r.json();}).then(data=>{releaseNotice.hidden=data.public_enabled===true;}).catch(()=>{releaseNotice.hidden=false;});
  fetch('/project-feedback/schema.json',{cache:'no-cache'}).then(r=>{if(!r.ok)throw Error();return r.json();}).then(data=>{
    schema=data;schema.roles.forEach((r,i)=>role.add(new Option(r.label,String(i))));
    schema.severity.forEach((v,i)=>{const label=document.createElement('label'),input=document.createElement('input'),dot=document.createElement('span'),text=document.createElement('span');input.type='radio';input.name='severity';input.value=String(i);input.required=true;dot.className='pf-dot pf-dot-'+i;dot.setAttribute('aria-hidden','true');text.textContent=v;label.append(input,dot,text);document.querySelector('#pf-severity').append(label);});
    role.disabled=false;submit.disabled=false;
  }).catch(()=>msg('Не удалось загрузить форму. Обновите страницу.','error'));
  form.addEventListener('submit',async e=>{
    e.preventDefault();if(busy||!schema||form.hidden||!form.reportValidity())return;
    setBusy(true);msg('','');
    try{
      const data=Object.fromEntries(new FormData(form));
      const response=await fetch('/api/project-feedback.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data),credentials:'same-origin'});
      const result=await response.json();
      if(!response.ok||result.ok!==true)throw Error(result.message||'Не удалось отправить обращение.');
      if(typeof result.id!=='string'||!/^[a-f0-9]{16}$/i.test(result.id))throw Error('Сервер не вернул номер обращения.');
      showSuccess(result.id);
    }catch(e){msg((e.message==='Failed to fetch'?'Нет связи с сервером.':e.message)+' Если статус отправки неясен, проверьте перед повторной отправкой.','error');}
    finally{setBusy(false);}
  });
})();
