import {Button, Input, Label, Modal, Spinner} from '@heroui/react';
import {useEffect, useRef, useState} from 'react';
import type {Entry, StudioTransport} from '../../contracts';
import {randomId} from '../../random-id';
import {errorText, type Messages} from '../../ui';

export function FileMutationDialog({entry, operation, workspace, portal, transport, t, onClose, onSaved}: {
  entry: Entry;
  operation: 'duplicate' | 'replace';
  workspace: string;
  portal: HTMLDivElement;
  transport: StudioTransport;
  t: Messages;
  onClose: () => void;
  onSaved: (entry: Entry) => void;
}) {
  const replacing = operation === 'replace';
  const heading = replacing ? t.replaceFile : t.duplicateFile;
  const dot = entry.name.lastIndexOf('.');
  const suffix = dot > 0 ? entry.name.slice(dot) : '';
  const title = dot > 0 ? entry.name.slice(0, dot) : entry.name;
  const copySuffix = ' · ' + t.copySuffix;
  const [name, setName] = useState(() => Array.from(title).slice(0, 191 - suffix.length - copySuffix.length).join('') + copySuffix + suffix);
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const fileInput = useRef<HTMLInputElement>(null);
  const request = useRef<AbortController | null>(null);
  const key = useRef<string | null>(null);
  useEffect(() => () => request.current?.abort(), []);

  async function submit() {
    if (request.current || (replacing ? !file : !name.trim())) return;
    const controller = new AbortController();
    request.current = controller;
    key.current ??= randomId();
    setBusy(true);
    setError('');
    try {
      const updated = replacing
        ? await transport.replaceFile!(workspace, entry.id, entry.revision, file!, key.current, controller.signal)
        : await transport.duplicateFile!(workspace, entry.id, entry.revision, name.trim(), key.current, controller.signal);
      if (!controller.signal.aborted) onSaved(updated);
    } catch (reason) {
      if (!controller.signal.aborted) setError(errorText(reason));
    } finally {
      request.current = null;
      if (!controller.signal.aborted) setBusy(false);
    }
  }

  return <Modal>
    <Modal.Backdrop isOpen isDismissable={!busy} isKeyboardDismissDisabled={busy}
      onOpenChange={open => { if (!open && !request.current) onClose(); }} UNSTABLE_portalContainer={portal}>
      <Modal.Container size="md" placement="center">
        <Modal.Dialog aria-label={heading}>
          <Modal.CloseTrigger isDisabled={busy}/>
          <Modal.Header><Modal.Heading>{heading}</Modal.Heading></Modal.Header>
          <form onSubmit={event => { event.preventDefault(); void submit(); }}>
            <Modal.Body>
              <p className="fms-muted">{replacing ? t.replaceFileHint : t.duplicateFileHint}</p>
              {replacing ? <>
                <p>{entry.name}</p>
                <input ref={fileInput} type="file" hidden accept={suffix || entry.mimeType || undefined} disabled={busy} onChange={event => {
                  key.current = null;
                  setFile(event.currentTarget.files?.[0] ?? null);
                }}/>
                <Button type="button" variant="secondary" isDisabled={busy} onPress={() => fileInput.current?.click()}>{t.choose}</Button>
                {file && <p role="status">{file.name}</p>}
              </> : <Label>
                {t.name}
                <Input autoFocus variant="secondary" value={name} maxLength={191} disabled={busy} onChange={event => {
                  key.current = null;
                  setName(event.target.value);
                }}/>
              </Label>}
              {error && <p role="alert" className="fms-error">{error}</p>}
            </Modal.Body>
            <Modal.Footer>
              <Button type="button" variant="secondary" isDisabled={busy} onPress={onClose}>{t.cancel}</Button>
              <Button type="submit" isDisabled={busy || (replacing ? file === null : !name.trim())}>{busy ? <Spinner size="sm"/> : heading}</Button>
            </Modal.Footer>
          </form>
        </Modal.Dialog>
      </Modal.Container>
    </Modal.Backdrop>
  </Modal>;
}
