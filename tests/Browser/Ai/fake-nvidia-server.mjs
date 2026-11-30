/**
 * Deterministic local OpenAI-compatible NVIDIA Perception HTTP stub for Playwright tests.
 * Tracks exact model invocation count (GET /__stats) so tests assert zero redundant model calls
 * during clarification edits, dependent master creation, proposal preview, or approval.
 */
import http from 'node:http';

const companyGstin = process.env.FAKE_NVIDIA_SELLER_GSTIN || '33BROWS1234F1Z2';
const sellerName = process.env.FAKE_NVIDIA_SELLER_NAME || 'Browser Optical Wholesale';
let calls = 0;

function buildSyntheticExtraction() {
    return {
        document_type: 'sales_invoice',
        supplier_name: sellerName,
        supplier_gstin: companyGstin,
        buyer_name: 'Apex Optical Dealers',
        invoice_number: 'OPT-BR-2026-01',
        invoice_date: '2026-11-20',
        subtotal: 900.0,
        tax_amount: 108.0,
        total_amount: 1008.0,
        optical_profile: true,
        lines: [
            {
                description: 'LB-364 Blue Cut Lens',
                sku_or_hsn: 'LB-364',
                quantity: 2,
                unit_price: 450,
                line_total: 900,
                lr: 'R',
                sph: '0.00',
                cyl: '-1.25',
                axis: 90,
            },
            {
                description: 'LB-364 Bifocal Lens',
                sku_or_hsn: 'LB-364',
                quantity: 1,
                unit_price: null,
                line_total: null,
                lr: 'L',
                sph: '+1.50',
                addition: '+2.00',
            },
        ],
    };
}

function handleRequest(req, res) {
    if (req.method === 'GET' && req.url === '/__stats') {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ calls }));
        return;
    }

    if (req.method === 'POST' && req.url && req.url.endsWith('/chat/completions')) {
        let body = '';
        req.on('data', (chunk) => { body += chunk; });
        req.on('end', () => {
            calls += 1;
            const responsePayload = {
                id: 'chatcmpl-browser-' + calls,
                object: 'chat.completion',
                model: 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning',
                choices: [
                    {
                        index: 0,
                        message: {
                            role: 'assistant',
                            content: JSON.stringify(buildSyntheticExtraction()),
                        },
                        finish_reason: 'stop',
                    },
                ],
                usage: {
                    prompt_tokens: 180,
                    completion_tokens: 95,
                    total_tokens: 275,
                },
            };
            res.writeHead(200, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify(responsePayload));
        });
        return;
    }

    res.writeHead(404, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ error: 'Not found' }));
}

const server = http.createServer(handleRequest);
server.on('checkExpectation', handleRequest);

const port = Number(process.env.FAKE_NVIDIA_PORT || 0);
server.listen(port, '127.0.0.1', () => {
    const addr = server.address();
    const listeningPort = typeof addr === 'object' && addr ? addr.port : port;
    process.stdout.write('FAKE_NVIDIA_READY ' + JSON.stringify({ port: listeningPort }) + '\n');
});
