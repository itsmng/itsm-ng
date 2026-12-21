$(function () {
    $('select[name="server_type"]').on('change.mailcollector', function () {
        $(this.form).find('input[name="server_mailbox"], input[name="accepted"], input[name="refused"]')
            .siblings('button').prop('disabled', this.value === '/pop');
    }).trigger('change.mailcollector');
});

function browseMailFolders(button) {
    const input = button.closest('.input-group').querySelector('input');
    const form = button.form;
    const data = new FormData(form);
    data.set('action', 'getFoldersList');
    data.set('input_id', input.name);
    data.set('server_mailbox', '');

    const dialog = $('<div>').text(__('Loading...')).dialog({
        title: input.labels[0].textContent,
        modal: true,
        maxHeight: 500,
        close() {
            $(this).dialog('destroy').remove();
        }
    });
    dialog.on('click', '.select_folder button', function () {
        $(input).val(this.value).trigger('change');
        dialog.dialog('close');
    });
    $.post(CFG_GLPI.root_doc + '/ajax/mailcollector.php', new URLSearchParams(data).toString())
        .done(html => dialog.html(html))
        .fail(() => dialog.text(__('An error occured trying to connect to collector.')));
}
