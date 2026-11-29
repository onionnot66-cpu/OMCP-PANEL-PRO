(() => {
    'use strict';
    const root = document.documentElement;
    const state = JSON.parse(document.getElementById('omcp-appearance-data').textContent);
    const light = { background:'#f0f2f7', surface:'#ffffff', text:'#202237', sidebar:'#e2e6f1' };
    const dark = { background:'#10111c', surface:'#202337', text:'#eef0ff', sidebar:'#171828' };
    const fonts = {system:'system-ui, sans-serif',plex:'"IBM Plex Sans", sans-serif',serif:'Georgia, serif',mono:'ui-monospace, monospace'};
    const media = value => typeof value === 'string' && /^\/branding\/(?:[\w-]+\/)*[\w-]+\.(?:png|jpe?g|webp|ico|mp4|webm)$/.test(value);
    function apply(theme, prefs = {}) {
        prefs = Object.fromEntries(Object.entries(prefs).filter(([,v])=>v !== undefined && v !== null && v !== ''));
        const t = { ...theme, ...(prefs.mode && prefs.mode !== theme.mode ? (prefs.mode === 'light' ? light : dark) : {}), ...prefs };
        root.dataset.omcpMode = t.mode === 'light' ? 'light' : 'dark';
        for (const key of ['primary','secondary','accent','background','sidebar','surface','text']) {
            if (/^#[0-9a-f]{6}$/i.test(t[key])) root.style.setProperty('--omcp-'+key,t[key]);
        }
        for (const [key,min,max,unit] of [['radius',0,32,'px'],['blur',0,32,'px'],['opacity',55,100,'%'],['animation',0,600,'ms']]) {
            const n=Number(t[key]);
            if (Number.isFinite(n)) root.style.setProperty('--omcp-'+key,Math.min(max,Math.max(min,n))+unit);
        }
        root.style.setProperty('--omcp-image',media(t.backgroundImage)?'url("'+t.backgroundImage+'")':'none');
        root.style.setProperty('--omcp-font',fonts[t.font]||fonts.system);
        root.dataset.omcpLogo=media(t.logo)?t.logo:'/assets/svgs/omcp.svg';
        root.dataset.omcpLoginLogo=media(t.loginLogo)?t.loginLogo:root.dataset.omcpLogo;
        root.dataset.omcpVideo=media(t.loginVideo)?t.loginVideo:'';
        root.dataset.omcpFooter=t.footer||'OMCP Panel';
        let icon=document.getElementById('omcp-brand-icon');
        if (!icon) {icon=document.createElement('link'); icon.id='omcp-brand-icon';icon.rel='icon';document.head.appendChild(icon);}
        icon.href=media(t.favicon)?t.favicon:'/assets/svgs/omcp.svg';
        document.querySelectorAll('[data-omcp-brand]').forEach(img=>{img.src=root.dataset.omcpLogo;});
    }
    window.OMCPAppearance = {state,apply};
    apply(state.theme,state.preferences);
    document.addEventListener('DOMContentLoaded',()=>apply(state.theme,state.preferences),{once:true});
})();
