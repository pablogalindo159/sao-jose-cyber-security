document.querySelectorAll('form[data-confirma]').forEach(f=>f.addEventListener('submit',e=>{if(!confirm(f.dataset.confirma))e.preventDefault()}));
document.querySelectorAll('[data-copia]').forEach(b=>b.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(b.dataset.copia);b.textContent='Copiado'}catch{b.textContent='Copie manualmente'}}));
document.querySelectorAll('.graf').forEach(g=>{
  const v=JSON.parse(g.dataset.valores),h=JSON.parse(g.dataset.horas),cz=g.querySelector('.cz'),d=g.querySelector('.dica');let at=v.length-1;
  const mostra=i=>{at=Math.max(0,Math.min(v.length-1,i));const x=at/(v.length-1)*g.clientWidth;cz.hidden=d.hidden=false;cz.style.left=x+'px';d.textContent=h[at]+' · '+(v[at]===null?'sem leitura':v[at].toLocaleString('pt-BR')+(g.dataset.unidade||'%'));const m=d.offsetWidth/2;d.style.left=Math.max(m,Math.min(g.clientWidth-m,x))+'px'};
  const some=()=>{cz.hidden=d.hidden=true};
  g.addEventListener('pointermove',e=>mostra(Math.round((e.clientX-g.getBoundingClientRect().left)/g.clientWidth*(v.length-1))));
  g.addEventListener('pointerleave',some);g.addEventListener('focus',()=>mostra(at));g.addEventListener('blur',some);
  g.addEventListener('keydown',e=>{if(e.key==='ArrowLeft'||e.key==='ArrowRight'){e.preventDefault();mostra(at+(e.key==='ArrowLeft'?-1:1))}});
});
if(document.body.dataset.atualiza)setInterval(()=>{if(!document.hidden&&!document.querySelector('details[open]')&&!['INPUT','SELECT','TEXTAREA'].includes(document.activeElement?.tagName))location.reload()},+document.body.dataset.atualiza*1000);
const mn=document.querySelector('.menu');if(mn)mn.addEventListener('click',()=>document.getElementById('menu').classList.toggle('aberto'));
document.querySelectorAll('[data-envia]').forEach(x=>x.addEventListener('change',()=>x.form.submit()));
addEventListener('keydown',e=>{if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){const b=document.querySelector('.busca input');if(b){e.preventDefault();b.focus();b.select()}}});
document.querySelectorAll('[data-imprime]').forEach(b=>b.addEventListener('click',()=>print()));
document.querySelectorAll('[data-plano]').forEach(s=>s.addEventListener('change',()=>{const o=s.selectedOptions[0];if(o.value)['valor','horas_remoto','visitas','servicos'].forEach(k=>{s.form.elements[k].value=o.getAttribute('data-'+k)||''})}));
