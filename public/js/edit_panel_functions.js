function editTextPanel(btn) {
    const editPanel = btn.closest('.edit-panel');
    const textPanel = editPanel.closest('.text-cont');
    const textField = textPanel.querySelector('.text-field');

    textField.dataset.txtCache = textField.innerText;

    // Switch buttons
    const confirmBtn = editPanel.querySelector('#edit-confirm');
    const abortBtn = editPanel.querySelector('#edit-abort');

    confirmBtn.style.display = 'inline-block';
    abortBtn.style.display = 'inline-block';
    btn.style.display = 'none';

    // Make the text field editable
    textField.setAttribute('contenteditable', true);
    if (textField.closest('.text-panel')) {
        textField.closest('.text-panel').classList.add('editMode');
    }
    textField.focus();

    var range, selection;
    if (document.createRange)//Firefox, Chrome, Opera, Safari, IE 9+
    {
        range = document.createRange();
        range.selectNodeContents(textField);
        range.collapse(false);
        selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
    } else if (document.selection)//IE 8 and lower
    {
        range = document.body.createTextRange();
        range.moveToElementText(textField);
        range.collapse(false);
        range.select();
    }
}

function abortTextPanelEdit(btn) {
    const editPanel = btn.closest('.edit-panel');
    const textPanel = editPanel.closest('.text-cont');
    const textField = textPanel.querySelector('.text-field');
    const editBtn = editPanel.querySelector('#edit-btn');
    const confirmBtn = editPanel.querySelector('#edit-confirm');

    btn.style.display = 'none';
    confirmBtn.style.display = 'none';
    editBtn.style.display = 'inline-block';

    textField.setAttribute('contenteditable', false);
    if (textField.closest('.text-panel')) {
        textField.closest('.text-panel').classList.remove('editMode');
    }
    textField.innerText = textField.dataset.txtCache;
    textField.removeAttribute('data-txtCache');
}

function confirmTextPanelEdit(btn) {
    const editPanel = btn.closest('.edit-panel');
    const textPanel = editPanel.closest('.text-cont');
    const textField = textPanel.querySelector('.text-field');
    const editBtn = editPanel.querySelector('#edit-btn');
    const abortBtn = editPanel.querySelector('#edit-abort');

    btn.style.display = 'none';
    abortBtn.style.display = 'none';
    editBtn.style.display = 'inline-block';

    textField.setAttribute('contenteditable', false);
    if (textField.closest('.text-panel')) {
        textField.closest('.text-panel').classList.remove('editMode');
    }
    textField.removeAttribute('data-txtCache');
}
