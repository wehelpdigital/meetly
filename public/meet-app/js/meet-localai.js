/*
 * LemonJuice: the AI on this computer (Settings › AI, "AI on my computer").
 *
 * The browser talks straight to an AI app running on the same computer, so the
 * words never leave it and no AI credits are used:
 *
 *   Ollama     http://localhost:11434   /api/tags, /api/chat with format: the JSON Schema
 *   LM Studio  http://localhost:1234    /v1/models, /v1/chat/completions with response_format json_schema
 *
 * Either app must let this site ask it (Ollama: OLLAMA_ORIGINS; LM Studio:
 * "Enable CORS"). What app, its address and the model stay in this browser
 * (localStorage meetly.localai); the server only knows the choice "local".
 *
 * LemonJuice's server writes what to ask (system, text, schema: AiAskLocal) and
 * checks the answer; MeetlyLocalAI.ask() only carries it there and back.
 */
(function () {
    'use strict';

    const KEY = 'meetly.localai';
    const KINDS = {
        ollama: { name: 'Ollama', url: 'http://localhost:11434' },
        lmstudio: { name: 'LM Studio', url: 'http://localhost:1234' },
    };

    function get() {
        let saved = {};
        try { saved = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { saved = {}; }
        const kind = KINDS[saved.kind] ? saved.kind : 'ollama';
        return { kind, url: clean(saved.url) || KINDS[kind].url, model: typeof saved.model === 'string' ? saved.model : '' };
    }

    function put(o) {
        const kind = KINDS[o.kind] ? o.kind : 'ollama';
        try { localStorage.setItem(KEY, JSON.stringify({ kind, url: clean(o.url) || KINDS[kind].url, model: String(o.model || '') })); } catch (e) { /* private window: kept for this visit only */ }
    }

    /** "localhost:11434/" → "http://localhost:11434". */
    function clean(url) {
        let u = String(url || '').trim().replace(/\/+$/, '');
        if (u && !/^https?:\/\//i.test(u)) u = 'http://' + u;
        return u;
    }

    /** Why the app could not be reached, in words that say what to do. */
    function unreachable(o) {
        const name = KINDS[o.kind].name;
        return o.kind === 'ollama'
            ? name + ' did not answer at ' + o.url + '. Is it running? It must also let ' + location.origin + ' ask it: set OLLAMA_ORIGINS (see the steps), then quit Ollama and open it again.'
            : name + ' did not answer at ' + o.url + '. Start its server (Developer tab), turn on “Enable CORS”, and load a model.';
    }

    async function call(o, path, body, signal, wait) {
        const ctl = new AbortController();
        const stop = () => ctl.abort();
        if (signal) {
            if (signal.aborted) stop();
            signal.addEventListener('abort', stop, { once: true });
        }
        const timer = setTimeout(stop, wait || 15000);
        let res;
        try {
            res = await fetch(o.url + path, body
                ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body), signal: ctl.signal }
                : { signal: ctl.signal });
        } catch (e) {
            if (signal && signal.aborted) throw e;
            throw new Error(ctl.signal.aborted ? KINDS[o.kind].name + ' took too long to answer. A smaller model answers faster.' : unreachable(o));
        } finally {
            clearTimeout(timer);
            if (signal) signal.removeEventListener('abort', stop);
        }
        let data = null;
        try { data = await res.json(); } catch (e) { data = null; }
        if (!res.ok) {
            const why = data && (data.error && (data.error.message || data.error)) || ('it answered ' + res.status);
            throw new Error(KINDS[o.kind].name + ': ' + why);
        }
        return data || {};
    }

    /** The models the app has. */
    async function models(o) {
        o = Object.assign(get(), o || {});
        o.url = clean(o.url);
        if (o.kind === 'ollama') {
            const d = await call(o, '/api/tags');
            return (d.models || []).map((m) => m.name || m.model).filter(Boolean);
        }
        const d = await call(o, '/v1/models');
        return (d.data || []).map((m) => m.id).filter((id) => id && !/embed/i.test(id));
    }

    /** Can the app be reached, with a model to use: the models, or an error saying what to do. */
    async function test(o) {
        const list = await models(o);
        if (!list.length) {
            throw new Error((o && o.kind === 'lmstudio')
                ? 'LM Studio has no model loaded. Download one (Discover tab), such as Qwen 2.5 7B or Llama 3.2, and load it.'
                : 'Ollama has no model yet. In a terminal, run: ollama pull qwen2.5:7b (or llama3.2 for a smaller one).');
        }
        return list;
    }

    /** The JSON in an answer, even with words or ``` around it. */
    function json(text) {
        const t = String(text || '').replace(/<think>[\s\S]*?<\/think>/g, '');
        try { return JSON.parse(t); } catch (e) { /* look inside */ }
        const a = t.indexOf('{'), b = t.lastIndexOf('}');
        if (a >= 0 && b > a) {
            try { return JSON.parse(t.slice(a, b + 1)); } catch (e) { /* fall through */ }
        }
        throw new Error('The AI on your computer did not answer in the shape asked. Try again, or choose a bigger model.');
    }

    /**
     * Asks the AI on this computer what LemonJuice's server wrote ({system, text, schema}) and returns its JSON answer.
     * A model answers in a few seconds to a few minutes, depending on the computer. Ollama is given room for a long
     * question (num_ctx: its own default, 2,048 to 4,096 tokens, would cut a part of a video short).
     */
    async function ask(q, signal) {
        const o = get();
        if (!o.model) throw new Error('Choose a model for the AI on your computer in Settings › AI.');
        const messages = [{ role: 'system', content: q.system }, { role: 'user', content: q.text }];
        const wait = 10 * 60 * 1000;
        if (o.kind === 'ollama') {
            const d = await call(o, '/api/chat', { model: o.model, stream: false, format: q.schema, messages, options: { temperature: 0.3, num_ctx: 16384 } }, signal, wait);
            return json(d.message && d.message.content);
        }
        const d = await call(o, '/v1/chat/completions', {
            model: o.model, messages, temperature: 0.3, stream: false,
            response_format: { type: 'json_schema', json_schema: { name: 'answer', strict: true, schema: q.schema } },
        }, signal, wait);
        return json(d.choices && d.choices[0] && d.choices[0].message && d.choices[0].message.content);
    }

    window.MeetlyLocalAI = { KINDS, get, put, clean, models, test, ask };
})();
