import { useEffect, useState } from 'react';
import { CheckCircle2, Loader2, XCircle } from 'lucide-react';
import api, { errorMessage } from '../lib/api';
import { formatDate, formatMinutes, formatMoney, formatTime, shiftLabel } from '../lib/format';
import { Field, Modal, useToast } from '../components/ui';
import { CheckInCell } from './CheckInPhoto';

/**
 * Approve a finished duty's payment, or reject the duty with a reason the staff member sees.
 * Staff pay can be changed; the client charge is fixed by the assignment.
 */
export default function ApproveDutyModal({ record, onClose, onSaved }) {
    const toast = useToast();
    const [form, setForm] = useState({ staff_amount: '' });
    const [rejecting, setRejecting] = useState(false);
    const [reason, setReason] = useState('');
    const [reasonError, setReasonError] = useState('');
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (!record) return;
        // A rejected duty has no pay on it; offer the shift rate again when approving it instead.
        setForm({ staff_amount: String(record.rejected_at ? record.staff_rate ?? 0 : record.staff_amount ?? 0) });
        setRejecting(false);
        setReason('');
        setReasonError('');
    }, [record]);

    if (!record) return null;

    const pay = Number(form.staff_amount || 0);
    const charge = Number(record.rejected_at ? record.client_rate || 0 : record.client_amount || 0);
    const changed = pay !== Number(record.rejected_at ? record.staff_rate : record.staff_amount);

    const approve = async () => {
        setSaving(true);
        try {
            await api.post(`/admin/attendance/${record.id}/approve`, { staff_amount: pay });
            toast(`Approved. ${record.staff?.name || 'Staff'} can now see ${formatMoney(pay)} in earnings.`);
            onSaved?.();
            onClose();
        } catch (e) {
            toast(errorMessage(e), 'error');
        } finally {
            setSaving(false);
        }
    };

    const reject = async () => {
        if (!reason.trim()) {
            setReasonError('Write why the duty is rejected. The staff member will see it.');
            return;
        }
        setSaving(true);
        try {
            await api.post(`/admin/attendance/${record.id}/reject`, { reason: reason.trim() });
            toast(`Duty rejected. ${record.staff?.name || 'Staff'} has been told why.`);
            onSaved?.();
            onClose();
        } catch (e) {
            if (e.response?.status === 422) setReasonError(Object.values(e.response.data.errors)[0][0]);
            else toast(errorMessage(e), 'error');
        } finally {
            setSaving(false);
        }
    };

    return (
        <Modal
            open={!!record}
            onClose={onClose}
            size="sm"
            title={rejecting ? 'Reject duty' : record.rejected_at ? 'Rejected duty' : 'Approve duty payment'}
            subtitle={`${record.staff?.name || 'Staff'} · ${formatDate(record.duty_date)}${record.client ? ` · ${record.client.name}` : ''}`}
            footer={
                rejecting ? (
                    <>
                        <button className="btn-secondary" onClick={() => setRejecting(false)} disabled={saving}>
                            Back
                        </button>
                        <button className="btn-primary bg-rose-600 hover:bg-rose-700" onClick={reject} disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <XCircle size={16} />} Reject duty
                        </button>
                    </>
                ) : (
                    <>
                        {!record.rejected_at && (
                            <button className="btn-secondary mr-auto text-rose-600" onClick={() => setRejecting(true)} disabled={saving}>
                                <XCircle size={16} /> Reject
                            </button>
                        )}
                        <button className="btn-secondary" onClick={onClose}>
                            Later
                        </button>
                        <button className="btn-primary" onClick={approve} disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <CheckCircle2 size={16} />}
                            {record.rejected_at ? 'Approve instead' : changed ? 'Save & approve' : 'Approve'}
                        </button>
                    </>
                )
            }
        >
            <div className="space-y-4">
                {record.rejected_at && (
                    <div className="rounded-2xl bg-rose-50 px-4 py-3 text-sm text-rose-700">
                        <p className="font-semibold">Rejected on {formatDate(record.rejected_at)}</p>
                        <p className="mt-0.5">{record.rejection_reason}</p>
                    </div>
                )}

                <div className="grid grid-cols-3 gap-2 rounded-2xl bg-slate-50 p-3 text-center">
                    <div>
                        <p className="text-[11px] font-semibold text-slate-400">SHIFT</p>
                        <p className="text-sm font-bold text-slate-800">{record.shift_hours ? shiftLabel(record.shift_hours, record.shift_type, { short: true }) : '-'}</p>
                    </div>
                    <div>
                        <p className="text-[11px] font-semibold text-slate-400">TIME</p>
                        <p className="text-sm font-bold text-slate-800">
                            {formatTime(record.clock_in)} - {formatTime(record.clock_out)}
                        </p>
                    </div>
                    <div>
                        <p className="text-[11px] font-semibold text-slate-400">WORKED</p>
                        <p className="text-sm font-bold text-slate-800">{formatMinutes(record.worked_minutes)}</p>
                    </div>
                </div>

                {record.has_selfie && (
                    <div className="rounded-2xl border border-slate-100 p-2.5">
                        <CheckInCell attendance={record} size="h-14 w-14" />
                    </div>
                )}

                {rejecting ? (
                    <>
                        <Field label="Why is this duty rejected? *" error={reasonError} hint="The staff member sees this in the app">
                            <textarea
                                className="input"
                                rows={3}
                                value={reason}
                                onChange={(e) => {
                                    setReason(e.target.value);
                                    setReasonError('');
                                }}
                                placeholder="e.g. You did not go to the client on this day"
                                autoFocus
                            />
                        </Field>
                        <p className="text-xs text-slate-500">The staff gets no pay and the client is not charged for this duty. You can still approve it later if needed.</p>
                    </>
                ) : (
                    <>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Staff pay (₹)" hint="Staff sees this in earnings">
                                <input type="number" min="0" className="input" value={form.staff_amount} onChange={(e) => setForm({ ...form, staff_amount: e.target.value })} />
                            </Field>
                            <Field label="Client charge (₹)" hint={record.invoice_id ? 'Already billed, locked' : 'Fixed, set on the assignment'}>
                                <input type="number" className="input bg-slate-50 font-semibold text-slate-700" value={charge} readOnly disabled />
                            </Field>
                        </div>
                        <div className={`flex items-center justify-between rounded-2xl px-4 py-3 ${charge - pay >= 0 ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-700'}`}>
                            <span className="text-sm font-semibold">Your profit on this duty</span>
                            <span className="text-lg font-extrabold">{formatMoney(charge - pay)}</span>
                        </div>
                        {changed && <p className="text-xs text-slate-500">Staff pay changed from the shift rate. The new amount will be used for payment.</p>}
                    </>
                )}
            </div>
        </Modal>
    );
}
