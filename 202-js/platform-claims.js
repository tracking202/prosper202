// Empty per-source fields carry no claim. Keep them out of the GET request so
// a long source list does not reach PHP's input count limit before the claims.
document.getElementById('claims').addEventListener('formdata', function (event) {
    const data = event.formData;
    for (const [name, value] of Array.from(data)) {
        if (/^(conv|rev|view)\[\d+\]$/.test(name) && typeof value === 'string' && value.trim() === '') {
            data.delete(name);
        }
    }
});
