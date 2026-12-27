/*
 * Check-in on a phone, in the browser.
 *
 * Built into one file that carries its own QR reader (jsQR). The browser's
 * BarcodeDetector would be smaller, but Safari on the iPhone does not have it,
 * and one way that works everywhere is easier to trust at a door than two.
 */
import jsQR from 'jsqr';

const door = document.getElementById('door');
const urls = JSON.parse(door.dataset.urls);
const words = JSON.parse(door.dataset.words);
const camera = document.getElementById('camera');
const video = camera.querySelector('video');
const answer = document.getElementById('answer');
const term = document.getElementById('term');
const found = document.getElementById('found');
const hint = document.getElementById('hint');
const canvas = document.createElement('canvas');
const context = canvas.getContext('2d', { willReadFrequently: true });

let busy = false;
let last = { code: null, at: 0 };
let hide = null;

async function post(url, data) {
    const response = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(data),
    });

    if (response.status === 403) {
        throw new Error(words.closed);
    }

    if (!response.ok) {
        throw new Error(words.offline_detail);
    }

    const json = await response.json();
    document.querySelector('#count span').textContent = `${json.count.in} / ${json.count.all}`;

    return json;
}

function show(result, lines) {
    const title = document.createElement('strong');
    title.textContent = words[result] ?? words.unknown;

    answer.replaceChildren(title, ...lines.filter(Boolean).map((line) => {
        const span = document.createElement('span');
        span.textContent = line;

        return span;
    }));
    answer.dataset.result = result;
    answer.hidden = false;
    navigator.vibrate?.(result === 'ok' ? 80 : [120, 80, 120]);

    clearTimeout(hide);
    // A yes clears itself for the next guest. Everything else waits for a tap,
    // because somebody has to be talked to.
    hide = result === 'ok' ? setTimeout(() => (answer.hidden = true), 1800) : null;
}

function describe(json) {
    show(json.result, [
        json.name,
        json.type && `${json.type} · ${json.code}`,
        json.result === 'used' && words.used_at.replace(':time', json.checked_in),
        json.detail,
    ]);
}

async function scanned(code) {
    // The camera sees the same code many times a second.
    if (busy || !answer.hidden || (code === last.code && Date.now() - last.at < 4000)) {
        return;
    }

    busy = true;

    try {
        describe(await post(urls.scan, { code }));
    } catch (error) {
        show('offline', [error instanceof TypeError ? words.offline_detail : error.message]);
    } finally {
        last = { code, at: Date.now() };
        busy = false;
    }
}

function look() {
    if (video.readyState >= video.HAVE_ENOUGH_DATA && !busy && answer.hidden) {
        // 480 pixels are enough for the code and keep an old phone cool.
        const scale = Math.min(1, 480 / Math.min(video.videoWidth, video.videoHeight));
        canvas.width = Math.round(video.videoWidth * scale);
        canvas.height = Math.round(video.videoHeight * scale);
        context.drawImage(video, 0, 0, canvas.width, canvas.height);

        const code = jsQR(context.getImageData(0, 0, canvas.width, canvas.height).data, canvas.width, canvas.height);

        if (code?.data) {
            scanned(code.data);
        }
    }

    setTimeout(() => requestAnimationFrame(look), 120);
}

document.getElementById('start').addEventListener('click', async (event) => {
    event.target.disabled = true;

    try {
        video.srcObject = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
        video.hidden = false;
        await video.play();
        camera.dataset.on = '';
        look();
        // The screen must not go dark between two guests.
        const awake = () => navigator.wakeLock?.request('screen').catch(() => {});
        awake();
        document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && awake());
    } catch {
        event.target.disabled = false;
        hint.textContent = words.no_camera;
        hint.hidden = false;
        term.focus();
    }
});

answer.addEventListener('click', () => {
    answer.hidden = true;
    // The same ticket held up again is a new question.
    last = { code: null, at: 0 };
});

let typing = null;
let asked = 0;

async function search() {
    const mine = ++asked;
    const value = term.value.trim();

    if (value.length < 2) {
        found.replaceChildren();
        hint.hidden = true;

        return;
    }

    try {
        const { tickets } = await post(urls.search, { term: value });

        // An older question that is answered late.
        if (mine !== asked) {
            return;
        }

        found.replaceChildren(...tickets.map(row));
        hint.textContent = words.nobody;
        hint.hidden = tickets.length > 0;
    } catch (error) {
        hint.textContent = error instanceof TypeError ? words.offline_detail : error.message;
        hint.hidden = false;
    }
}

function row(ticket) {
    const item = document.createElement('li');
    const text = document.createElement('span');
    const more = document.createElement('small');
    const button = document.createElement('button');

    text.textContent = ticket.name;
    more.textContent = [ticket.type, ticket.code, ticket.checked_in && words.used_at.replace(':time', ticket.checked_in)].filter(Boolean).join(' · ');
    text.append(more);

    button.type = 'button';
    button.textContent = ticket.checked_in ? words.undo : words.admit;
    button.setAttribute('aria-label', `${button.textContent}: ${ticket.name}, ${ticket.type}, ${ticket.code}`);
    button.className = ticket.checked_in ? '' : 'go';
    button.disabled = !ticket.admits;
    button.addEventListener('click', async () => {
        button.disabled = true;

        try {
            const json = await post(ticket.checked_in ? urls.undo : urls.admit, { ticket: ticket.id, since: ticket.since });

            if (json.result !== 'undone') {
                describe(json);
                camera.scrollIntoView({ block: 'nearest' });
            }
        } catch (error) {
            show('offline', [error instanceof TypeError ? words.offline_detail : error.message]);
        }

        search();
    });

    item.append(text, button);

    return item;
}

term.addEventListener('input', () => {
    clearTimeout(typing);
    typing = setTimeout(search, 250);
});
