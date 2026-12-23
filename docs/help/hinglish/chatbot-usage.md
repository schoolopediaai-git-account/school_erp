---
module: M22
title: Chatbot usage — who asks the chatbot how much
roles: [super_admin, admin, principal]
abilities: [reports.chatbot]
screens:
  - /reports/chatbot-usage
keywords:
  - chatbot usage
  - chatbot report
  - bot usage report
  - assistant usage
  - who uses the chatbot
  - who asks the chatbot
  - chatbot questions by person
  - ai calls
  - ai tokens
  - thumbs up
  - thumbs down
  - chatbot kaun use karta hai
  - chatbot sabse zyada kaun use karta hai
  - bot kitna use hua
  - bot se kisne poocha
  - chatbot ka report
audience: principal, admin
---

# Chatbot usage

**Reports → Chatbot usage** dikhata hai ki staff mein kaun school chatbot se
sawaal poochta hai, kitne, aur chatbot kitni baar jawab de paaya. Ye sirf padhne ke liye
hai. Ye admin aur principal ko milta hai; kisi aur role ko tabhi milta hai
jab **System → Permissions** par (*Chatbot usage*) tick ho.

Sirf sawaal rakhe jaate hain, chatbot ke jawab kabhi nahi, isliye report kabhi
jawab nahi dikhata. Sawaal mein kisi student ka naam ho sakta hai — isiliye page shuru mein
sirf admin aur principal ko milta hai.

## Report dekhein

1. **Reports → Chatbot usage** kholein.
2. **From** aur **To** — kin dino ko ginna hai. Ye is mahine ki pehli tareekh se
   aaj tak khulta hai. Din India ke time se hain: 5 tareekh ko raat 11:30 baje poocha gaya sawaal
   5 tareekh mein ginta hai.
3. **Role** — sirf ek role ke log dikhayein, jaise *Teacher*. *All roles*
   sabko dikhata hai.
4. **Search** — kisi vyakti ka naam ka hissa type karke use dhoondhein.
5. Upar ke chaar figures un sabko ginte hain jinhe filters aane dete hain, sirf
   screen par dikh rahe page ko nahi:
   - **Questions asked** — range mein chatbot se poocha gaya har sawaal.
   - **People who used it** — kitne alag logon ne kam se kam ek sawaal poocha.
   - **Answered for sure** — un sawaalon ka hissa jinka chatbot ne
     turant jawab diya, bina wapas kuch pooche.
   - **AI calls** — chatbot ne kitni baar AI se madad maangi, neeche bheje aur
     mile tokens ke saath.
6. Table mein har us vyakti ki ek line hai jisne kam se kam ek sawaal poocha:
   - **Person** — unka naam, neeche unka role.
   - **Questions** — unhone kitne sawaal pooche.
   - **Answered** — turant jawab mile.
   - **Did you mean** — chatbot ne vikalp diye, ya wapas poocha ki kaun sa student
     ya class matlab tha.
   - **Not answered** — chatbot ko nahi pata tha. Ye woh sawaal hain jo
     **System → Bot training** use sikha sakta hai.
   - **Not in role** — unhone kuch aisa maanga jo unka role nahi khol sakta, isliye
     chatbot ne mana kiya.
   - **Up / down** — unhone kitne jawab helpful aur not helpful mark kiye.
   - **AI calls** — unke kitne sawaal AI ke paas gaye.
   - **Last used** — unke aakhri sawaal ki date aur time (India time).
7. Kisi column heading par click karke us se sort karein; dobara click karke kram
   ulta karein. Ye sabse zyada sawaal wale ko pehle dikhakar khulta hai.
8. Kisi vyakti par click karke unka side panel kholein: unki ginti, din-dar-din unke
   sawaal, aur unke aakhri 20 sawaal, har ek ke saath chatbot ne kya kiya.
   Band karne ke liye **Esc** ya **X** dabayein.
9. **Kisi bhi number par click karein** — vyakti ki line par ginti, table ke neeche **Total** line par,
   unke side panel mein, ya *Questions asked*, *Answered for
   sure* aur *AI calls* tiles — aur dekhein uske peechhe kya hai: sawaal (kisne
   poocha, kya type kiya, chatbot ne kya kiya, kaun sa jawab match hua, time
   aur koi thumbs up ya down), ek page par 25, naye pehle. Vyakti ka number sirf
   unke sawaal dikhata hai; Total sabke dikhata hai. From, To, Role aur
   Search filters tab bhi laagu rehte hain. *AI calls* AI ki har call dikhata hai:
   provider, naam hata kar sawaal ka roop, usne kaun sa jawab chuna,
   kaam kiya ya nahi, aur tokens. Vyakti ke side panel se kholne par list ke upar
   **Back to** unka naam hota hai. 0 ke peechhe kuch nahi hota aur woh
   link nahi hota.
10. **Export to Excel** unhi filters ke liye har vyakti ko download karta hai, sirf
   screen ka page nahi, AI tokens in aur out extra columns mein.

## Sawaal hatayein

<!-- ability: reports.chatbot:delete -->

1. **Reports → Chatbot usage** kholein aur kisi number par click karein — jaise kisi
   vyakti ka **Not answered** count — taaki uske peechhe ke sawaalon ki list khule.
2. Ek sawaal hatane ke liye uski line ke aakhir mein laal **Remove** dabayein,
   phir confirm karne ke liye dobara **Remove** dabayein.
3. List ke sabhi sawaal hatane ke liye upar laal **Remove all N in this
   list** dabayein. Confirmation theek-theek batata hai kya jaayega — sawaal ka
   prakaar, kiske, aur dates — aur sirf wahi jaate hain: From, To, Role aur
   Search filters list ki tarah laagu hote hain.
4. List aur page ki har ginti turant update hoti hai, aur side panel
   usi list par rehta hai.

Hataya gaya sawaal records mein rehta hai, par ab is report mein kahin nahi
ginta aur **System → Bot training** ki unanswered list mein bhi nahi aata.
AI calls hataye nahi ja sakte. Har hatana **Activity
log** mein likha jaata hai, kitne sawaal gaye — unka text kabhi nahi. Hatane ke liye
**System → Permissions** par *Chatbot usage* ka *Delete* tick chahiye; admin aur
principal ke paas ye hai.

## Kya galat ho sakta hai

- **Page menu mein nahi hai.** Aapke role ke paas *Chatbot usage* nahi hai.
  Admin se kahein ki **System → Permissions** par tick karein.
- **Koi vyakti nahi dikh raha.** Unhone in dates mein kuch nahi poocha, ya Role ya
  Search filter unhe chhupa raha hai. **Clear filters** dabayein.
- **Figures kam lag rahe hain.** Jo login hata diya gaya, uska naam nahi rehta,
  isliye uske sawaal yahan nahi ginte.
- **Ek bhi AI call nahi.** AI band hai, ya har sawaal ka jawab bina AI ke
  mil gaya. AI settings **System → Bot training** par hain.
- **Aaj ke sawaal abhi nahi dikh rahe.** Page **To** din ke ant tak ginta hai;
  **To** ko aaj par le aayein.
