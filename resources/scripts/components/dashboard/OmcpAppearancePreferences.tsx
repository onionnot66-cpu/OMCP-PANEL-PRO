import React, { FormEvent, useState } from 'react';
import http from '@/api/http';
import ContentBox from '@/components/elements/ContentBox';

type Preferences = { mode?: 'dark' | 'light'; opacity?: number; backgroundImage?: string };
type Engine = { state: { theme: Record<string, unknown>; preferences: Preferences }; apply: (theme: Record<string, unknown>, prefs: Preferences) => void };

export default () => {
    const engine = (window as Window & { OMCPAppearance?: Engine }).OMCPAppearance;
    const [values, setValues] = useState<Preferences>(engine?.state.preferences || {});
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    if (!engine) return null;
    const save = async (event: FormEvent) => {
        event.preventDefault();
        setBusy(true);
        try {
            await http.put('/api/client/omcp/appearance', values);
            engine.state.preferences = values;
            engine.apply(engine.state.theme, values);
            setMessage('Appearance saved.');
        } catch { setMessage('Could not save appearance. Check the image path and try again.'); }
        finally { setBusy(false); }
    };
    return <ContentBox title="Appearance">
        <form onSubmit={save} className="omcp-appearance-form">
            <div className="omcp-fields">
                <label>Color mode<select value={values.mode || ''} onChange={e => setValues({...values, mode: e.target.value as Preferences['mode'] || undefined})}>
                    <option value="">Panel default</option><option value="dark">Dark</option><option value="light">Light</option>
                </select></label>
                <label>Surface opacity (%)<input type="number" min={55} max={100} placeholder="Panel default" value={values.opacity ?? ''} onChange={e => setValues({...values, opacity: e.target.value ? Number(e.target.value) : undefined})} /></label>
                <label>Background image<input type="text" placeholder="/branding/background.webp" maxLength={192} value={values.backgroundImage || ''} onChange={e => setValues({...values, backgroundImage:e.target.value || undefined})} /></label>
            </div>
            <div className="omcp-actions"><button type="submit" disabled={busy} className="omcp-pref-submit">Save appearance</button>
            <button type="button" disabled={busy} onClick={() => {setValues({}); setMessage('Panel defaults selected. Save to apply.');}}>Use panel defaults</button>
            <span role="status">{message}</span></div>
        </form>
    </ContentBox>;
};
