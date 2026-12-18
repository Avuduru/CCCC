export function debounce(func, wait) {
    let timeout;
    return function (...args) {
        clearTimeout(timeout);
        timeout = setTimeout(() => func.apply(this, args), wait);
    };
}

// A content type's name from its menu item (the item also holds a small "what it covers" line)
export function typeName(item) {
    return (item.querySelector('.dd-name') || item).textContent.trim();
}
