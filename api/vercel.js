const { handler } = require('serverlesswp/wordpress');

// A standard Node.js handler. Vercel's bridge for AWS-style handlers crashes
// once a function is over 250 MB, so translate the request into the event
// serverlesswp expects here instead.

// Headers that describe the original transfer, not the body we send back.
const SKIP_HEADERS = new Set(['content-length', 'transfer-encoding', 'connection', 'keep-alive']);

async function readBody(req) {
    const chunks = [];
    for await (const chunk of req) {
        chunks.push(chunk);
    }
    return Buffer.concat(chunks);
}

module.exports = async function vercelHandler(req, res) {
    try {
        const body = await readBody(req);

        const response = await handler({
            httpMethod: req.method,
            // Includes the query string, as serverlesswp expects on Vercel.
            path: req.url,
            headers: { ...req.headers },
            body: body.length ? body.toString('base64') : '',
            isBase64Encoded: body.length > 0,
        });

        res.statusCode = response.statusCode || 200;

        const cookies = [];
        for (const [name, value] of Object.entries(response.headers || {})) {
            const lower = name.toLowerCase();
            if (lower === 'set-cookie') {
                cookies.push(...[].concat(value));
            }
            else if (!SKIP_HEADERS.has(lower)) {
                res.setHeader(name, value);
            }
        }
        if (Array.isArray(response.cookies)) {
            cookies.push(...response.cookies);
        }
        if (cookies.length) {
            res.setHeader('set-cookie', cookies);
        }

        const encoding = response.isBase64Encoded ? 'base64' : 'utf8';
        res.end(Buffer.from(response.body || '', encoding));
    }
    catch (err) {
        console.error(err);
        if (!res.headersSent) {
            res.statusCode = 500;
            res.setHeader('content-type', 'text/plain; charset=utf-8');
        }
        res.end('There was a problem, check your function logs for clues.');
    }
};
