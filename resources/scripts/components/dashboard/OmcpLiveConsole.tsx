import React, { FormEvent, useEffect, useRef, useState } from 'react';
import tw from 'twin.macro';

const historyLimit = 65536;

export default function OmcpLiveConsole({ instance }: { instance: string }) {
    const [enabled, setEnabled] = useState(false);
    const [status, setStatus] = useState('Disconnected');
    const [history, setHistory] = useState('');
    const [query, setQuery] = useState('');
    const [follow, setFollow] = useState(true);
    const [command, setCommand] = useState('');
    const [writable, setWritable] = useState(false);
    const socket = useRef<WebSocket | null>(null);
    const terminal = useRef<HTMLPreElement>(null);

    useEffect(() => {
        if (!enabled) return;
        if (window.location.protocol !== 'https:') {
            setStatus('HTTPS is required for console access.');
            setEnabled(false);
            return;
        }
        let stopped = false;
        let attempts = 0;
        let timer: ReturnType<typeof setTimeout>;
        const connect = () => {
            if (stopped) return;
            setStatus('Connecting…');
            const ws = new WebSocket('wss://' + window.location.host + '/omcp-console-ws/' + encodeURIComponent(instance), 'omcp.console.v2');
            socket.current = ws;
            const decoder = new TextDecoder();
            let receiving = false;
            ws.onopen = () => {
                if (stopped) return;
                setStatus('Connected');
                setWritable(ws.protocol === 'omcp.console.v2');
            };
            ws.onmessage = event => {
                if (stopped || typeof event.data !== 'string' || event.data.length > 16384) return;
                try {
                    const data = JSON.parse(event.data);
                    attempts = 0;
                    if (data.type === 'notice' && typeof data.message === 'string') {
                        setStatus(data.message.slice(0, 140));
                    } else if (data.type === 'output' && typeof data.data === 'string' && data.data.length <= 4668) {
                        const first = !receiving;
                        if (data.gap) decoder.decode();
                        const bytes = Uint8Array.from(atob(data.data), c => c.charCodeAt(0));
                        const delta = (data.gap ? '\n[Output gap]\n' : '') + decoder.decode(bytes, { stream: true });
                        receiving = true;
                        setHistory(previous => ((first ? '' : previous) + delta).slice(-historyLimit));
                        setStatus('Streaming');
                    } else if (!receiving && ['live', 'waiting'].includes(data.state) && typeof data.output === 'string') {
                        setHistory(data.output.slice(-3500));
                        setStatus(data.state === 'live' ? 'Connected · latest snapshot' : 'Waiting for output');
                    }
                } catch { ws.close(1002, 'Invalid console data'); }
            };
            ws.onclose = event => {
                if (stopped) return;
                setWritable(false);
                setHistory('');
                if (event.code === 1008 || ++attempts > 5) {
                    setStatus(event.code === 1008 ? 'Console access ended.' : 'Connection unavailable.');
                    setEnabled(false);
                    return;
                }
                setStatus('Reconnecting…');
                timer = setTimeout(connect, Math.min(1000 * 2 ** (attempts - 1), 15000));
            };
        };
        connect();
        return () => {
            stopped = true;
            clearTimeout(timer);
            if (socket.current) socket.current.close();
            socket.current = null;
            setWritable(false);
            setHistory('');
        };
    }, [enabled, instance]);

    useEffect(() => {
        if (follow && terminal.current) terminal.current.scrollTop = terminal.current.scrollHeight;
    }, [history, follow, query]);

    const send = (event: FormEvent) => {
        event.preventDefault();
        const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
        if (!csrf || !command.trim() || socket.current?.readyState !== WebSocket.OPEN) return;
        socket.current.send(JSON.stringify({ type: 'command', command, csrf }));
        setCommand('');
    };
    const visible = query ? history.split('\n').filter(line => line.toLowerCase().includes(query.toLowerCase())).join('\n') : history;
    return (
        <section css={tw`mt-4 rounded-lg bg-neutral-900 p-4 text-neutral-100`} aria-label="Live console">
            <div css={tw`flex items-center justify-between gap-2`}>
                <h4 css={tw`font-semibold`}>Server console</h4>
                <button type="button" onClick={() => { setEnabled(!enabled); setStatus('Disconnected'); }}>
                    {enabled ? 'Disconnect' : 'Connect'}
                </button>
            </div>
            <p role="status" css={tw`text-xs text-neutral-300 my-2`}>{status}</p>
            {enabled && <>
                <div css={tw`flex flex-wrap gap-3 items-center text-sm`}>
                    <input aria-label="Filter console output" placeholder="Filter output" value={query} onChange={e => setQuery(e.target.value)} css={tw`bg-neutral-800 rounded px-2 py-1`} />
                    <label><input type="checkbox" checked={follow} onChange={e => setFollow(e.target.checked)} /> Follow</label>
                    <button type="button" onClick={() => setHistory('')}>Clear display</button>
                </div>
                <pre ref={terminal} tabIndex={0} aria-label="Console output" css={tw`bg-black text-neutral-200 rounded mt-3 p-3 h-64 overflow-auto whitespace-pre-wrap break-words text-xs`}>{visible}</pre>
                <form onSubmit={send} css={tw`flex mt-2 gap-2`}>
                    <input aria-label="Minecraft command" placeholder="Minecraft command" maxLength={256} disabled={!writable} value={command} onChange={e => setCommand(e.target.value)} css={tw`bg-neutral-800 rounded p-2 min-w-0 flex-1`} />
                    <button type="submit" disabled={!writable || !command.trim()}>Send</button>
                </form>
            </>}
        </section>
    );
}
