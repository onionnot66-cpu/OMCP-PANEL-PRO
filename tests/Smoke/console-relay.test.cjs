'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const { once } = require('node:events');
const { WebSocket } = require('ws');
const { createRelay, validateOrigins } = require('../../scripts/omcp-console-relay.cjs');

const origin = 'https://panel.example.com';
const id = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
const initial = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';
const replacement = 'cccccccc-cccc-4ccc-cccc-cccccccccccc';
const epoch = 'a'.repeat(64);

async function listen(server) {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    return server.address().port;
}

test('relay validates exact origins and refuses external upstream', () => {
    assert.throws(() => validateOrigins('http://panel.example.com', 'http://127.0.0.1:8080'));
    assert.throws(() => validateOrigins(origin, 'http://example.com'));
    assert.throws(() => validateOrigins(origin + '/path', 'http://127.0.0.1:8080'));
});

test('actual WebSocket handshake, snapshot and grant revocation', { timeout: 10000 }, async () => {
    let generation = initial;
    let allowed = true;
    const upstream = http.createServer((req, res) => {
        if (!allowed || req.headers.cookie !== 'fixture_session=valid'
            || req.headers.origin !== origin || req.url !== '/api/client/omcp/instances/' + id + '/console-live') {
            res.writeHead(403); res.end(); return;
        }
        res.setHeader('Content-Type', 'application/json');
        res.end(JSON.stringify({ generation, epoch, state: 'live', output: 'fixture log', captured_at: '2026-11-29T00:00:00Z' }));
    });
    const upstreamPort = await listen(upstream);
    const relay = createRelay({ origin, upstream: 'http://127.0.0.1:' + upstreamPort, interval: 50 });
    const relayPort = await listen(relay.server);
    const url = 'ws://127.0.0.1:' + relayPort + '/omcp-console-ws/' + id;
    const clients = [];
    function connect(source, cookie) {
        const ws = new WebSocket(url, { origin: source, headers: { Cookie: cookie }, handshakeTimeout: 3000 });
        clients.push(ws);
        return ws;
    }
    async function rejected(source, cookie) {
        const ws = connect(source, cookie);
        const [err] = await once(ws, 'error');
        assert.match(err.message, /403/);
    }
    try {
        await rejected('https://evil.example.com', 'fixture_session=valid');
        await rejected(origin, 'fixture_session=wrong');
        const ws = connect(origin, 'fixture_session=valid');
        const [raw] = await once(ws, 'message');
        const data = JSON.parse(raw.toString());
        assert.equal(data.output, 'fixture log');
        assert.equal(data.generation, undefined);
        const closed = once(ws, 'close');
        generation = replacement;
        assert.equal((await closed)[0], 1008);
        const next = connect(origin, 'fixture_session=valid');
        await once(next, 'message');
        const denied = once(next, 'close');
        allowed = false;
        assert.equal((await denied)[0], 1008);
        await rejected(origin, 'fixture_session=valid');
    } finally {
        for (const client of clients) client.terminate();
        relay.close();
        upstream.closeAllConnections();
        upstream.close();
    }
});


test('v2 console deltas and scoped command forwarding', { timeout: 15000 }, async () => {
    const secret = 'fixture-only-' + 's'.repeat(48);
    const previousSecret = process.env.OMCP_CONSOLE_PUSH_SECRET;
    process.env.OMCP_CONSOLE_PUSH_SECRET = secret;
    let generation = initial;
    let commands = [];
    const csrf = 'C'.repeat(40);
    const upstream = http.createServer(async (req, res) => {
        if (req.headers.cookie !== 'fixture_session=valid' || req.headers.origin !== origin) {
            res.writeHead(403).end(); return;
        }
        const base = '/api/client/omcp/instances/' + id;
        if (req.method === 'GET' && req.url === base + '/console-live') {
            res.setHeader('Content-Type', 'application/json');
            res.end(JSON.stringify({ generation, epoch, state:'live', output:'initial', captured_at:null }));
            return;
        }
        if (req.method === 'POST' && req.url === base + '/action' && req.headers['x-csrf-token'] === csrf) {
            const parts = [];
            for await (const part of req) parts.push(part);
            commands.push(JSON.parse(Buffer.concat(parts).toString()));
            res.writeHead(202, {'Content-Type':'application/json'}).end('{}');
            return;
        }
        res.writeHead(403).end();
    });
    const upstreamPort = await listen(upstream);
    const relay = createRelay({origin, upstream:'http://127.0.0.1:' + upstreamPort, interval:200});
    const relayPort = await listen(relay.server);
    const client = new WebSocket('ws://127.0.0.1:' + relayPort + '/omcp-console-ws/' + id,
        'omcp.console.v2', {origin, headers:{Cookie:'fixture_session=valid'}, handshakeTimeout:3000});
    const next = async () => JSON.parse((await once(client,'message'))[0].toString());
    const push = async (text,start,grant=initial,frameEpoch=epoch,token=secret) => {
        const bytes = Buffer.from(text);
        const response = await fetch('http://127.0.0.1:' + relayPort + '/_omcp/frames', {
            method:'POST', headers:{Authorization:'Bearer ' + token,'Content-Type':'application/json'},
            body:JSON.stringify({epoch:frameEpoch,frames:[{instance:id,grant,stream:'b'.repeat(32),start,end:start+bytes.length,gap:false,data:bytes.toString('base64')}]}),
        });
        await response.body?.cancel();
        return response.status;
    };
    try {
        assert.equal((await next()).output,'initial');
        assert.equal(await push('blocked',0,initial,epoch,'wrong'),403);
        assert.equal(await push('wrong grant',0,replacement),204);
        assert.equal(await push('wrong epoch',0,initial,'c'.repeat(64)),204);
        const first = next();
        assert.equal(await push('hello',0),204);
        assert.deepEqual(await first,{type:'output',data:Buffer.from('hello').toString('base64'),gap:false});
        const second = next();
        assert.equal(await push('world',10),204);
        assert.deepEqual(await second,{type:'output',data:Buffer.from('world').toString('base64'),gap:true});
        const notice = next();
        client.send(JSON.stringify({type:'command',command:'list',csrf}));
        assert.deepEqual(await notice,{type:'notice',message:'Command queued.'});
        assert.deepEqual(commands,[{action:'command',command:'list',generation:initial}]);
        const closed = once(client,'close');
        generation = replacement;
        assert.equal((await closed)[0],1008);
    } finally {
        client.terminate();
        relay.close();
        upstream.closeAllConnections();
        upstream.close();
        if (previousSecret === undefined) delete process.env.OMCP_CONSOLE_PUSH_SECRET;
        else process.env.OMCP_CONSOLE_PUSH_SECRET = previousSecret;
    }
});
