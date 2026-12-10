import { config } from './config.js';
import { state } from './state.js';
import { t } from './i18n.js';
import { showSearchResults, bookNotFoundRow } from './ui.js';
import { countEvent } from './analytics.js';

export async function handleSearch() {
    const searchQuery = document.getElementById('search-query');
    const searchResults = document.getElementById('search-results');

    const query = searchQuery.value.trim();
    // One character is just the start of typing: wait for more (saves the sources' rate limits)
    if ([...query].length < 2) {
        searchResults.classList.add('hidden');
        return;
    }

    const type = state.type;

    // Drop answers that arrive after the user switched type or changed the query
    const stale = () => state.type !== type || searchQuery.value.trim() !== query;
    // Books: a pasted link (Goodreads, Hardcover, Google Books, Open Library) is looked up as that book.
    // Sent base64url in `q`, like translate: a URL inside a query string trips the WAF.
    const bookLink = type === 'book' && /^(https?:\/\/|www\.)\S+$/i.test(query);
    try {
        const url = bookLink
            ? `${config.WORKER_URL}?type=book_link&q=${b64url(query.startsWith('www.') ? 'https://' + query : query)}`
            : `${config.WORKER_URL}?query=${encodeURIComponent(query)}&type=${type}`;
        const resp = await fetch(url);
        if (stale()) return;
        // Decide by status, not body: the CDN's own 429/403 pages are HTML, not JSON
        if (!resp.ok) {
            showSearchMessage(resp.status === 429 ? t('search.busy') : t('search.failed'));
            return;
        }
        const data = await resp.json();
        if (stale()) return;
        if (bookLink && !(data && data.docs && data.docs.length)) {
            showSearchMessage(t('book.link_unknown'));
            document.getElementById('search-results').appendChild(bookNotFoundRow(query));
            return;
        }
        if (data) {
            showSearchResults(data, type);
            countEvent(`searched-${type}`, { oncePerPage: true });
        }
    } catch (err) {
        console.error('Search Error:', err);
        if (!stale()) showSearchMessage(navigator.onLine === false ? t('search.offline') : t('search.failed'));
    }
}

function b64url(text) {
    const bytes = new TextEncoder().encode(text);
    let bin = '';
    bytes.forEach(b => { bin += String.fromCharCode(b); });
    return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

// One line in the results box instead of results (busy / failed / offline)
function showSearchMessage(text) {
    const box = document.getElementById('search-results');
    box.innerHTML = '';
    const line = document.createElement('div');
    line.className = 'search-result-item search-msg';
    line.textContent = text;
    box.appendChild(line);
    box.classList.remove('hidden');
}
