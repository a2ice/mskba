export function handleMessageSubmitShortcut(event) {
    const field=event.target;
    if(event.defaultPrevented||event.key!=='Enter'||!(event.ctrlKey||event.metaKey)||event.altKey||event.shiftKey||event.isComposing||event.repeat)return;
    if(!field?.matches?.('textarea[data-message-submit-shortcut]'))return;
    const form=field.form;
    if(!form||field.disabled||field.hidden||field.readOnly||form.hidden||form.dataset.chatCanPost==='false'||form.getAttribute('aria-busy')==='true')return;
    const submit=[...form.elements].find(control=>control.type==='submit'&&control.form===form&&!control.hidden);
    if(!submit||submit.disabled||submit.hidden||!field.value.trim())return;
    event.preventDefault();
    form.requestSubmit(submit);
}
if(typeof document!=='undefined')document.addEventListener('keydown',handleMessageSubmitShortcut);
