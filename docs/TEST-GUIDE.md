# Test Lala Pay with demo betting companies

Open `https://YOUR-ADDRESS/demo` and type your `LALAPAY_DEMO_KEY`. The page shows every demo sign-in, the password and the
6-digit codes. No real money, no real bank.

| Company | Best for |
|---|---|
| **Habesha Bet** | Trying payments yourself |
| **Addis Play** | The pop-up "You should set your limits first" and starting a company |
| **Test Sport** | Test tools for programmers. A robot agent plays a payment every 10 minutes |

Use your computer for the betting site and your **phone for the agent**. That is how it is in real life.

## 1. A deposit

1. Phone: open the **Agent app** of Habesha Bet and sign in as **Hana Mulugeta**. The button at the top says **Online**.
2. Computer: press **Open the betting site**, type 500, press **Deposit**. Choose **Telebirr**, then **Continue**.
3. You see the account of the agent. Press **I have paid** and type any transaction number, for example `TEST12345`.
4. Phone: the deposit appears by itself. Open it, press **The money arrived**, tick the box, confirm.
5. Computer: "Your deposit is complete". The balance of the player is 500 higher, the balance of the agent 500 lower.

Try also: **Another amount arrived**, **Nothing arrived**, and the same transaction number a second time.

## 2. A withdrawal

1. Computer: type 300, press **Withdraw**. Give any phone number and name.
2. Phone: open it under **Withdrawals**, press **Start**, type a transaction number, press **I sent the money**.
3. The balance of the agent is 300 higher.

Try also: the player cancels while waiting; the agent presses **I have a problem**.

## 3. Nobody is there

Phone: sign out, wait two minutes, and make a deposit. The player sees **"No agent is available. Please come back after 5 minutes."**

## 4. The office (Habesha Bet)

- As **owner**: open an agent, press **Take out**. It waits: you cannot approve your own request.
- As **finance** (private window): **Approvals**, then approve. Now the balance goes down.
- **Top-up and cash-out**: two requests are waiting. A cash-out needs two different people.
- Look at **Reports**, **Balance control**, **History of changes**, **Emergency stop**.

## 5. A new company (Addis Play)

1. Office of Addis Play as owner: the pop-up asks for the limits. Check them and press **Save and confirm limits**.
2. **Lala Pay administration**: Companies, Addis Play, **Activate**. Before step 1 this button does not work.

## 6. For programmers (Test Sport)

**Developer tools > Test tools**: press **Play** beside a story, for example "Your answer gets lost". You see each step.
Open a payment window, send a message, look at the logs.

On the demo betting site the cents of an amount also choose a problem: `500.41` loses an answer, `500.43` is refused.

## When something is wrong

Write down the DP- or WD- number, the time, and what you expected. In the office, **Find anything** shows the whole story of that number.
For the system itself: administration, **System health**, or `php artisan lalapay:doctor`.
