/** Words for codes, in one place. English only for now; another language means another copy of this file. */
const W: Record<string, string> = {
  // deposits
  CREATED: 'Starting', AWAITING_PAYMENT: 'Waiting for payment', PAYMENT_SUBMITTED: 'Check your account', PAYMENT_NOT_FOUND: 'Payment not found', EXPIRED: 'Time ended', CONFIRMED: 'Confirmed',
  PROVIDER_CREDIT_PENDING: 'Confirming with betting site', NO_AGENT_AVAILABLE: 'No agent available', FAILED_PROVIDER: 'Betting site refused', FAILED: 'Failed',
  RECOVERY_PENDING: 'Confirming with betting site', PROVIDER_CONFIRM_PENDING: 'Paid, confirming', PROVIDER_RELEASE_PENDING: 'Returning balance',
  // withdrawals
  HOLD_PENDING: 'Holding player balance', PLAYER_BALANCE_HELD: 'Looking for an agent', AGENT_ASSIGNED: 'New', PROCESSING: 'Processing', PAYOUT_CLAIMED: 'Paid, confirming',
  CANCELLED: 'Cancelled', CANCEL_PENDING: 'Cancelling', FROZEN_FOR_REVIEW: 'Frozen', EXCEPTION_REVIEW: 'Needs a decision', HOLD_FAILED: 'Hold failed',
  EXCEPTION_RESOLVED_CREDIT_AGENT: 'Decided: agent credited', EXCEPTION_RESOLVED_UNPAID: 'Decided: not paid',
  // agents and accounts
  ACTIVE: 'Active', PENDING: 'Waiting', SUSPENDED: 'Suspended', BLOCKED: 'Blocked', RISK_FROZEN: 'Risk freeze', INACTIVE: 'Switched off', PENDING_APPROVAL: 'Waiting for approval', REJECTED: 'Refused', REMOVED: 'Removed', ARCHIVED: 'Archived',
  // presence
  ONLINE: 'Online', IDLE: 'Idle', AWAY: 'Away', BUSY: 'Busy', OFFLINE: 'Offline',
  // funding and approvals
  SUBMITTED: 'Sent', UNDER_REVIEW: 'Being checked', APPROVED: 'Approved', EXECUTED: 'Done', WITHDRAWN: 'Taken back', DRAFT: 'Draft', TOPUP: 'Top-up', CASHOUT: 'Cash-out',
  // companies, connections, webhooks
  OFFBOARDING: 'Closing', TERMINATED: 'Closed', ENABLED: 'On', DISABLED: 'Off', TESTING: 'Being tested', CERTIFIED: 'Certified', DEGRADED: 'Problems', DELIVERED: 'Delivered', EXHAUSTED: 'Gave up', REVOKED: 'Stopped', DEACTIVATED: 'Released', READY: 'Ready', RUNNING: 'Working', QUEUED: 'Waiting',
  PRODUCTION: 'Live', SANDBOX: 'Test', CLOSED: 'Working', OPEN: 'Open', HALF_OPEN: 'Trying again', AVAILABLE: 'Checked', QUARANTINED: 'Dangerous file',
  // ledger
  ADMIN_TOPUP: 'Top-up', WITHDRAWAL_CREDIT: 'Withdrawal paid', WITHDRAWAL_EXCEPTION_CREDIT: 'Withdrawal decided', COMMISSION_CREDIT: 'Commission', ADJUSTMENT_CREDIT: 'Correction in', DEPOSIT_DEBIT: 'Deposit', MANUAL_DEPOSIT_DEBIT: 'Manual deposit',
  ADMIN_DEDUCTION: 'Taken out', ADJUSTMENT_DEBIT: 'Correction out', REVERSAL: 'Reversed',
  // missing payments and result messages
  SEARCH_OPEN: 'Agent must look', SEARCH_AGENT_SAYS_NO: 'Agent says no', SEARCH_FOUND: 'Found and added', SEARCH_NOT_FOUND: 'Not found', PUBLIC_REF: 'Number in the address for messages', SECRET: 'Secret for messages of the site', RESULT_SECRET: 'Secret for our result messages',
  DEPOSIT_RESULT: 'Deposit', WITHDRAWAL_RESULT: 'Withdrawal', PAYMENT_SEARCH_RESULT: 'Missing payment', RESULT_SUCCESS: 'Success', RESULT_FAILED: 'Failed', RESULT_CANCELLED: 'Cancelled', RESULT_EXPIRED: 'Time over',
  WHY_NOT_STARTED: 'The player did nothing', WHY_PLAYER_LEFT: 'The player closed the page', WHY_CLOSED_BY_SITE: 'The betting site closed the page', WHY_KEY_STOPPED: 'The key was stopped', WHY_NOT_PAID: 'Not paid', WHY_NO_AGENT: 'No agent', WHY_PAYMENT_NOT_FOUND: 'Payment not found', WHY_ADDED_BY_HAND: 'Added by hand', WHY_PLAYER_CANCELLED: 'The player cancelled', WHY_STOPPED_BY_SUPPORT: 'Stopped by staff', WHY_WRONG_DETAILS: 'Wrong account or name', WHY_NOT_POSSIBLE: 'It could not be paid',
  REPORTPAYMENTRESULT: 'Tell the result', 'deposit.result': 'Deposit result', 'withdrawal.result': 'Withdrawal result', 'payment_search.result': 'Search result', 'order.money_taken': 'You took the balance', 'order.money_back': 'You gave the balance back',
  // reasons
  REDIRECT: 'Give to another agent', CANCEL: 'Cancel and return balance', AGENT: 'Agent', NETWORK: 'Bank or network', PLAYER_DETAILS: 'Player details', SYSTEM: 'System', OTHER: 'Other', NONE: 'No effect', NEGATIVE: 'Counts against agent',
  // who
  PLAYER: 'Player', STAFF: 'Staff', PROVIDER: 'Betting site', TENANT_USER: 'Staff', SAAS_USER: 'Lala Pay', TENANT: 'Company', SAAS: 'Lala Pay',
  // risk
  LOW: 'Low', MEDIUM: 'Medium', HIGH: 'High', CRITICAL: 'Critical', DEPOSIT: 'Deposit', WITHDRAWAL: 'Withdrawal', DEPOSITS: 'Deposits', WITHDRAWALS: 'Withdrawals', BOTH: 'Both', MANUAL_DEPOSIT: 'Manual deposit',
  INVESTIGATING: 'Being checked', RESOLVED_CLEARED: 'Cleared', RESOLVED_CONFIRMED: 'Confirmed problem', ESCALATED: 'Sent higher', FLAGGED: 'Flagged', REPORTED: 'Taken back by betting site', RESOLVED_ACTIONED: 'Action taken', RESOLVED_AGENT_RECREDITED: 'Agent got the balance back', RESOLVED_NO_RECREDIT: 'Agent did not get it back', POSTED: 'Paid', OUTSTANDING: 'Open', SETTLED: 'Paid', RECOVERED: 'Paid',
};
export const word = (code: string | null | undefined): string => (code ? W[code] ?? code.charAt(0) + code.slice(1).toLowerCase().replace(/_/g, ' ') : '–');

export type Tone = 'good' | 'warn' | 'bad' | 'info' | 'plain';
const TONES: Record<Tone, string[]> = {
  good: ['CONFIRMED', 'ACTIVE', 'APPROVED', 'EXECUTED', 'ONLINE', 'ENABLED', 'DELIVERED', 'READY', 'CLOSED', 'AVAILABLE', 'SETTLED', 'RECOVERED', 'EXCEPTION_RESOLVED_CREDIT_AGENT', 'RESOLVED_CLEARED', 'CERTIFIED'],
  warn: ['PAYMENT_SUBMITTED', 'PENDING', 'PENDING_APPROVAL', 'SUBMITTED', 'UNDER_REVIEW', 'IDLE', 'BUSY', 'SUSPENDED', 'EXCEPTION_REVIEW', 'MEDIUM', 'REPORTED', 'DEGRADED', 'HALF_OPEN', 'OUTSTANDING', 'INVESTIGATING', 'FLAGGED', 'OFFBOARDING'],
  bad: ['PAYMENT_NOT_FOUND', 'NO_AGENT_AVAILABLE', 'FAILED_PROVIDER', 'FAILED', 'HOLD_FAILED', 'FROZEN_FOR_REVIEW', 'BLOCKED', 'RISK_FROZEN', 'REJECTED', 'EXHAUSTED', 'HIGH', 'CRITICAL', 'QUARANTINED', 'RESOLVED_CONFIRMED', 'ESCALATED'],
  info: ['AWAITING_PAYMENT', 'AGENT_ASSIGNED', 'PROCESSING', 'RECOVERY_PENDING', 'PROVIDER_CONFIRM_PENDING', 'PROVIDER_RELEASE_PENDING', 'PROVIDER_CREDIT_PENDING', 'PAYOUT_CLAIMED', 'PLAYER_BALANCE_HELD', 'HOLD_PENDING', 'CANCEL_PENDING', 'TESTING', 'RUNNING', 'QUEUED', 'CREATED'],
  plain: [],
};
export const tone = (code: string): Tone => (Object.keys(TONES) as Tone[]).find((t) => TONES[t].includes(code)) ?? 'plain';

const FIELD: Record<string, string> = {
  REQUIRED: 'Please fill this in.', ONE_NEEDED: 'At least one of the two must be on.', HTTPS: 'The address must start with https://.', NO_OK: 'Your server did not answer OK to the test message.', SIGNATURE_NOT_CHECKED: 'Your server accepted a message with a wrong signature. It must refuse it.', FORMAT: 'This does not look right.', UNKNOWN: 'Please choose another one.', TAKEN: 'This is used already.', MIN: 'This is too short or too small.', MAX: 'This is too long or too big.', LENGTH: 'The length is not right.', EMAIL: 'This is not an email address.', INVALID: 'This does not look right.',
  WEAK: 'Use at least 12 characters that are not easy to guess.', TOO_SHORT: 'Use at least 12 characters.', TOO_COMMON: 'This password is too easy to guess.', WRONG: 'This is not correct.', EXPIRED: 'This link is too old. Ask for a new one.', BELOW_MIN: 'This is lower than the smallest value.', ABOVE_MAX: 'This is higher than the largest value.', MISSING: 'This is still missing.', NUMERIC: 'Please use a number.', DECIMAL: 'Please use a number like 100.00.', INTEGER: 'Please use a whole number.', POSITIVE: 'This must be more than zero.', SIZE: 'The file is too big. The limit is 10 MB.', PICTURE: 'Please choose a JPG, PNG or WEBP picture.', TYPE: 'This kind of file is not accepted.', ALL_ZERO: 'At least one value must be more than zero.', SCALE: 'Use at most two decimals.', WINDOW: 'Please choose a shorter time.', RANGE: 'This is outside the allowed range.', NOT_SUPPORTED: 'This is not supported.', WRONG_COMPANY_KIND: 'Test connections are for test companies, live connections for real ones.', TEST_ONLY: 'This one is only for tests.', NOT_CERTIFIED: 'This betting site has not been certified yet.', NOT_AVAILABLE: 'This is not available.', TOO_DEEP: 'There are too many levels.', NOT_ALLOWED: 'This is not allowed.', PRIVATE: 'This address cannot be reached from the internet.',
};
export const fieldWord = (code: string | undefined): string | undefined => (code ? FIELD[code] ?? 'Please check this.' : undefined);

const PARTS: Record<string, string> = {
  customized_deposits: 'deposits with another amount', customized: 'deposits with another amount', funding_requests: 'top-up and cash-out', agent_payment_accounts: 'payment accounts', integrations: 'betting site connection', ledger: 'balance entries',
  support_lookup: 'find anything', post: 'pay out', view: 'see', run_now: 'publish now', export: 'download', reparent: 'move under another agent', risk_freeze: 'freeze for a check', release_risk_freeze: 'end the freeze', pnf: 'payment not found',
  resolve_on_behalf_confirm: 'confirm for an agent', resolve_on_behalf_pnf: 'close as not found for an agent', create_pending_reversal: 'write a debt', view_sensitive: 'see private numbers', deduct_balance: 'take from the balance', topup_balance: 'add to the balance',
  resolve_frozen_paid: 'decide a frozen one: paid', resolve_frozen_unpaid_cancel: 'decide a frozen one: cancel', resolve_frozen_unpaid_redirect: 'decide a frozen one: other agent', resolve_post_payout_exception: 'decide a payment without held balance',
  closing: 'daily closing', float_control: 'balance control', presence: 'who is online', routing: 'giving out work', users: 'staff', manage_overrides: 'change rights of one person', activate_deactivate: 'switch on and off', duplicate_refs: 'same bank number twice', payout_refs: 'payout numbers',
};
/** A right in words: "fraud.rules.edit" → "Fraud: rules, edit". */
export const right = (key: string): string => {
  const [first, ...rest] = key.split('.').map((x) => PARTS[x] ?? x.replace(/^view_/, 'see ').replace(/_/g, ' '));
  return first.charAt(0).toUpperCase() + first.slice(1) + ': ' + rest.join(', ');
};
