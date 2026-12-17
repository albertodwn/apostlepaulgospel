(()=>{
 const home=document.querySelector('#minLinks');
 const bar=document.querySelector('body > header, body > nav');
 if(!bar||!window.HTMLDialogElement)return;
 const sections=[
  ['Read & study',[['Scripture','./#scripture'],['Bible','bible.html'],['Daily walk','journey.html'],['Teachings','./#teachings'],['Sermon series','series.html'],['Books','./#books'],['Reading room','reader.html'],['Prayer journal','journey.html#journal']]],
  ['Listen & watch',[['Music','./#music'],['Albums','albums.html'],['Gospel Radio','radio.html'],['Podcasts','podcasts.html'],['Videos','./#videos'],['Events & live','ministry.php']]],
  ['Community',[['Community feed','community.php?social=feed'],['Prayer wall','community.php?social=wall'],['Testimonies','community.php?social=wall&view=testimonies'],['Artist & ministry','profile.html']]],
  ['Personal',[['My dashboard','dashboard.html'],['Member access','community.php'],['Notifications','notifications.html'],['Daily reminders','./#reminders'],['Install & offline Bible','./#offline'],['Publishing panel','panel.php'],['Privacy Policy','privacy.html'],['Terms of Use','terms.html']]]
 ];
 const host=document.createElement('div');host.id='exploreHost';
 const shadow=host.attachShadow({mode:'open'});
 shadow.innerHTML=`<style>
 :host{display:inline-flex;--fg:#13233e;--bg:#faf7ef;--card:white;--border:#ded5c4;--accent:#805322;font:15px/1.4 system-ui;text-align:left;letter-spacing:normal}
 :host([data-dark]){--fg:#fff9ee;--bg:#0b1629;--card:#172744;--border:#384760;--accent:#efca87}
 *{box-sizing:border-box}
 button,a{font:600 14px system-ui;color:var(--fg);cursor:pointer;text-decoration:none;display:flex;align-items:center;gap:8px;border-radius:24px;border:1px solid var(--border);background:var(--card);min-height:44px;padding:10px 14px}
 button:hover,a:hover,:focus-visible{outline:2px solid var(--accent);outline-offset:1px}
 #open{background:#142440;color:#fff9ec;border-color:#63708a}
 svg{width:18px;height:18px;color:#f1c57f;flex:none}
 dialog{background:var(--bg);color:var(--fg);width:min(660px,94vw);max-width:100%;max-height:88vh;max-height:88dvh;overscroll-behavior:contain;border:1px solid var(--border);border-radius:22px;padding:0;box-shadow:0 20px 80px #0005}
 dialog::backdrop{background:#030c1dbb}
 header{background:var(--bg);position:sticky;top:0;display:flex;align-items:center;justify-content:space-between;padding:15px 20px;border-bottom:1px solid var(--border)}
 h2{font:30px Georgia;margin:0}
 h3{font:700 12px system-ui;text-transform:uppercase;color:var(--accent);letter-spacing:.13em;margin:18px 0 10px}
 main{padding:0 20px calc(24px + env(safe-area-inset-bottom))}
 section{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}
 a{border-radius:12px;overflow-wrap:anywhere;min-height:48px}
 a[aria-current]{background:#efc886;color:#142440}
 @media(max-width:590px){section{grid-template-columns:repeat(2,minmax(0,1fr))}dialog{margin:auto 0 0;width:100%;border-radius:22px 22px 0 0}main{padding-inline:14px}a{font-size:13px;padding:10px}#open{font-size:13px;padding-inline:11px}}
 </style><button id="open" aria-haspopup="dialog" aria-controls="menu"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 5h20M2 12h20M2 19h20"/></svg>Explore</button>
 <dialog id="menu" aria-labelledby="heading"><header><h2 id="heading">Explore</h2><button autofocus>Close ×</button></header><main></main></dialog>`;
 const dialog=shadow.querySelector('dialog'),content=shadow.querySelector('main'),trigger=shadow.querySelector('#open');
 function theme(){host.toggleAttribute('data-dark',document.body.classList.contains('dark'))}
 theme();new MutationObserver(theme).observe(document.body,{attributes:true,attributeFilter:['class']});
 for(const [name,links] of sections){
  const label=document.createElement('h3');label.textContent=name;
  const grid=document.createElement('section');content.append(label,grid);
  for(const [title,url] of links){
   const a=document.createElement('a');a.href=url;a.textContent=title;
   if(url==='radio.html'){a.target='_blank';a.rel='noopener';a.setAttribute('aria-label','Gospel Radio (opens in a new tab)')}
   a.onclick=e=>{
    dialog.close();
    if(!home||e.ctrlKey||e.metaKey||e.shiftKey||!url.startsWith('./#'))return;
    e.preventDefault();
    const target=url.slice(3);
    if(target==='offline'||target==='reminders'){
     const box=document.querySelector(target==='offline'?'#appTools':'#reminders');
     box.open=true;if(target==='offline')document.querySelector('#offlinePanel').open=true;
     box.scrollIntoView({block:'start'});box.querySelector('summary').focus({preventScroll:true})
    }else{
     const n=['scripture','teachings','music','books','videos'].indexOf(target);
     if(n>=0)document.querySelectorAll('nav[aria-label="Explore"] button')[n]?.click()
    }
   };
   grid.append(a)
  }
 }
 trigger.onclick=()=>{
  for(const a of content.querySelectorAll('a')){
   const active=home?(a.hash===(location.hash||'#scripture')&&a.pathname==='/'):a.pathname===location.pathname&&a.search===location.search&&a.hash===location.hash;
   if(active)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current')
  }
  dialog.showModal();dialog.scrollTop=0;document.body.classList.add('exploring')
 };
 dialog.onclose=()=>document.body.classList.remove('exploring');
 dialog.querySelector('button').onclick=()=>dialog.close();
 dialog.onclick=e=>{if(e.target===dialog)dialog.close()};
 window.addEventListener('pagehide',()=>dialog.close());
 const style=document.createElement('style');
 style.textContent='body.exploring{overflow:hidden} :focus-visible{outline:3px solid #bb862e;outline-offset:3px} body>.apgTop>[hidden]{display:none} body > .apgTop{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px} @media(max-width:540px){body>.apgTop>a:first-child{font-size:17px} body>.apgTop>:nth-child(2):not(#exploreHost){order:3} body>.apgTop:has(>:nth-child(3)):not(:has(>:nth-child(4)))>:nth-child(2){flex-basis:100%;width:fit-content;text-align:left}}';
 document.head.append(style);
 if(home){
  document.querySelector('#searchBox').insertBefore(host,document.querySelector('#matches'));
  home.hidden=true;document.body.classList.add('hasExplore')
 }else{
  if(location.pathname.endsWith('/community.php')){
   for(const link of bar.querySelectorAll('a[href="dashboard.html"],a[href="bible.html"],a[href="notifications.html"]'))link.hidden=true;
  }
  bar.classList.add('apgTop');bar.append(host)
 }
})();
