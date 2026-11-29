(() => {
    'use strict';
    const editor = document.getElementById('omcp-editor');
    const engine = window.OMCPAppearance;
    const status = document.getElementById('omcp-theme-status');
    const fields = Array.from(editor.querySelectorAll('[data-field]'));
    const palettes = {
        dark:{mode:'dark',primary:'#8168ed',secondary:'#433782',accent:'#73dad3',sidebar:'#171828',background:'#10111c',surface:'#202337',text:'#eef0ff'},
        light:{mode:'light',primary:'#5344ac',secondary:'#e5dffc',accent:'#226e70',sidebar:'#e2e6f1',background:'#f0f2f7',surface:'#ffffff',text:'#202237'},
        forest:{mode:'dark',primary:'#39775b',secondary:'#234a39',accent:'#a5db9c',sidebar:'#152620',background:'#0f1b17',surface:'#20352b',text:'#e4f3e9'}
    };
    function read() {
        return Object.fromEntries(fields.map(f=>[f.dataset.field, f.type==='number' ? Number(f.value) : f.value||null]));
    }
    function show(theme) {
        fields.forEach(f=>{f.value=theme[f.dataset.field] ?? '';});
        engine.apply(read());
    }
    let revision=Number(editor.dataset.revision);
    show(engine.state.theme);
    editor.addEventListener('input', e=>{if(e.target.dataset.field) engine.apply(read());});
    document.getElementById('omcp-preset').onchange=e=>show({...engine.state.theme,...palettes[e.target.value]});
    const buttons = Array.from(editor.querySelectorAll('button'));
    let busy=false;
    async function publish(operation) {
        if (busy || (operation==='save' && !editor.reportValidity())) return;
        if (operation!=='save' && !window.confirm(operation==='reset'?'Replace the saved theme with panel defaults?':'Restore the previous saved theme?')) return;
        busy=true;buttons.forEach(b=>{b.disabled=true;});
        try {
            const response=await fetch(editor.dataset.endpoint,{method:'PUT',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':editor.elements._token.value},body:JSON.stringify({operation,revision,theme:read()})});
            const data=await response.json();
            if(!response.ok) throw Error(Object.values(data.errors||{}).flat().join(' ') || data.message || 'Save failed.');
            revision=data.revision;
            engine.state.theme=data.theme;
            editor.dataset.rollback=String(data.canRollback);
            show(data.theme);
            status.textContent='Saved revision '+revision+'.';
        } catch(e) {status.textContent=e.message;}
        finally {busy=false;buttons.forEach(b=>{b.disabled=b.dataset.operation==='rollback' && editor.dataset.rollback!=='true';});}
    }
    editor.dataset.rollback=String(!editor.querySelector('[data-operation="rollback"]').disabled);
    editor.onsubmit=e=>{e.preventDefault();publish('save');};
    editor.querySelectorAll('[data-operation]').forEach(b=>{b.onclick=()=>publish(b.dataset.operation);});
    document.getElementById('omcp-export').onclick=()=>{
        const link=document.createElement('a');const url=URL.createObjectURL(new Blob([JSON.stringify(read(),null,2)],{type:'application/json'}));
        link.href=url;link.download='omcp-theme.json';link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
    };
    document.getElementById('omcp-import').onchange=async e=>{
        const file=e.target.files[0];if(!file)return;
        try {
            if(file.size>16384) throw Error('Theme JSON exceeds 16 KiB.');
            const data=JSON.parse(await file.text());
            if(!data || typeof data!=='object' || Array.isArray(data) || Object.keys(data).some(k=>!fields.some(f=>f.dataset.field===k))) throw Error('Invalid theme fields.');
            show({...engine.state.theme,...data});status.textContent='Previewing imported theme. Save to publish.';
        } catch(err){status.textContent=err.message;}
        e.target.value='';
    };
})();