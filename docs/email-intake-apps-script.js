/**
 * Gmail to Rumble email intake.
 *
 * Install in script.google.com while signed in as eric@thebeartraxs.com.
 * Set RUMBLE_SECRET to the same value configured in WordPress, then add
 * a time-driven trigger for importRumbleOrderEmails.
 */
const RUMBLE_ENDPOINT = 'https://thebeartraxs.com/wp-json/rumble/v1/email-order';
const RUMBLE_SECRET = 'replace-with-rumble-email-intake-secret';
// Do not exclude the imported/skipped labels here. Gmail labels belong to the
// whole thread, so doing that can hide a new message added to an older thread.
const SEARCH_QUERY = '{to:orders@thebeartraxs.com from:orders@thebeartraxs.com} after:2026/7/16 -in:spam -in:trash';
const INTAKE_CUTOFF = new Date('2026-07-17T17:50:00-04:00');
const SEARCH_PAGE_SIZE = 100;
const SEARCH_MAX_THREADS = 500;
const IMPORTED_PROPERTY_PREFIX = 'rumbleImportedMessage:';

function importRumbleOrderEmails() {
  const importedLabel = GmailApp.getUserLabelByName('Rumble Imported') || GmailApp.createLabel('Rumble Imported');
  const skippedLabel = GmailApp.getUserLabelByName('Rumble Skipped') || GmailApp.createLabel('Rumble Skipped');
  const properties = PropertiesService.getScriptProperties();

  for (let start = 0; start < SEARCH_MAX_THREADS; start += SEARCH_PAGE_SIZE) {
    const threads = GmailApp.search(SEARCH_QUERY, start, SEARCH_PAGE_SIZE);
    if (!threads.length) break;

    threads.forEach(thread => {
      thread.getMessages().forEach(message => {
        const messageId = message.getId();
        if (properties.getProperty(IMPORTED_PROPERTY_PREFIX + messageId)) return;
        const reachedOrders = message.getTo().toLowerCase().includes('orders@thebeartraxs.com')
          || message.getFrom().toLowerCase().includes('orders@thebeartraxs.com');
        if (!reachedOrders) return;
        if (message.getDate() < INTAKE_CUTOFF) {
          // This label is informational only; it must not suppress the other
          // messages in this thread from future intake runs.
          thread.addLabel(skippedLabel);
          return;
        }

        const payload = {
          id: messageId,
          threadId: thread.getId(),
          from: message.getFrom(),
          replyTo: message.getReplyTo(),
          to: message.getTo(),
          cc: message.getCc(),
          date: message.getDate().toISOString(),
          subject: message.getSubject(),
          bodyPlain: message.getPlainBody(),
          displayUrl: 'https://mail.google.com/mail/u/0/#all/' + message.getId(),
          attachments: message.getAttachments().map(file => ({
            filename: file.getName(),
            mimeType: file.getContentType(),
            sizeBytes: file.getBytes().length
          }))
        };

        try {
          const response = UrlFetchApp.fetch(RUMBLE_ENDPOINT, {
            method: 'post',
            contentType: 'application/json',
            payload: JSON.stringify(payload),
            headers: {'X-Rumble-Email-Secret': RUMBLE_SECRET},
            muteHttpExceptions: true
          });

          const status = response.getResponseCode();
          if (status >= 200 && status < 300) {
            // Track success per message. The WordPress endpoint also deduplicates
            // by this same Gmail message ID, making retries safe.
            properties.setProperty(IMPORTED_PROPERTY_PREFIX + messageId, new Date().toISOString());
            thread.addLabel(importedLabel);
          } else {
            // Leave failed messages unrecorded so the next trigger retries them.
            console.log('Rumble import failed for ' + messageId + ': ' + status + ' ' + response.getContentText());
          }
        } catch (error) {
          // Leave failed messages unrecorded so the next trigger retries them.
          console.log('Rumble import exception for ' + messageId + ': ' + error);
        }
      });
    });

    if (threads.length < SEARCH_PAGE_SIZE) break;
  }
}
