<?php

namespace App\Modules\Knowledge\Seeding;

use App\Modules\Knowledge\Enums\DocumentTopic;

/**
 * The prose of the synthetic dealer documents: per topic a title, an opening paragraph, paragraphs that carry
 * the dealer's own figures, one sentence cut in two by a paragraph break (the way text extracted from a PDF
 * often is) that also carries a figure, paragraphs of general policy that every dealer shares, and a closing
 * paragraph. `{name}`-style placeholders are filled by DocumentGenerator.
 */
final class PolicyTexts
{
    /**
     * @return array{title: string, intro: string, facts: list<string>, split: array{string, string}, generic: list<string>, closing: string}
     */
    public static function for(DocumentTopic $topic): array
    {
        return match ($topic) {
            DocumentTopic::Warranty => self::warranty(),
            DocumentTopic::TradeIn => self::tradeIn(),
            DocumentTopic::Financing => self::financing(),
            DocumentTopic::Service => self::service(),
            DocumentTopic::Returns => self::returns(),
        };
    }

    /** @return array{title: string, intro: string, facts: list<string>, split: array{string, string}, generic: list<string>, closing: string} */
    private static function warranty(): array
    {
        return [
            'title' => '{name} Certified Used Vehicle Warranty',
            'intro' => '{name} in {city}, {province}, stands behind every used vehicle it sells. This document explains what the {name} Certified Warranty covers, how long it lasts and what you need to do to keep it in force. It applies to vehicles bought from our {city} showroom, and it is written in plain language so that you know what to expect before you sign the bill of sale.',
            'facts' => [
                'Powertrain coverage. The engine, transmission and drive axles are covered for {pm} months or {pk} km, whichever comes first, counted from the delivery date shown on your bill of sale. Covered parts include the cylinder block, pistons, crankshaft, transmission case, torque converter and differential gears. Repairs are done at our {city} service department or at another licensed repair facility that we approve in advance.',
                'Comprehensive coverage. The air conditioning, power steering, front suspension, brake hydraulics and charging system are included for {bm} months or {bk} km. Wear items such as brake pads, tires, wiper blades and light bulbs are never covered, because they are expected to wear out through normal use.',
                'Deductible. Each approved repair visit carries a deductible of ${ded}. If several covered parts are repaired during the same visit you pay the deductible once. When a repair turns out not to be covered, you pay only the diagnostic fee that was quoted when you dropped the vehicle off.',
                'Roadside assistance. Towing to the nearest authorized repair facility, battery boosts, flat tire changes and lockout service are included for {rs} months from delivery. Call the number printed on your warranty card, or our front desk at {phone}, and tell the operator that your vehicle was sold by {name}.',
            ],
            'split' => [
                'Transferring the warranty. If you sell the vehicle privately while it is still under warranty, the remaining coverage can be passed on to the new owner. This adds to the resale value of the vehicle, and the new owner receives exactly the same terms that you had. The only cost is a one-time transfer fee of',
                '${tf}, paid at the {city} service desk within 30 days of the sale. Bring the bill of sale between the two of you and a copy of the warranty card.',
            ],
            'generic' => [
                'What is not covered. Damage caused by accidents, misuse, racing, towing beyond the manufacturer\'s limit, flooding or fire is not covered. Neither are repairs needed because routine maintenance was skipped, or because the vehicle was modified in a way that changes how the covered parts are loaded. Cosmetic items, such as paint, trim, upholstery and glass chips, are not covered either.',
                'Keeping the warranty valid. Have the oil and filter changed at the intervals in the owner\'s manual, and keep every receipt. You may do the maintenance at any licensed shop, not only ours, but we may ask to see the receipts before approving a claim. A missing receipt does not void the warranty by itself, but a long gap in the service history can.',
                'Questions and complaints. If you disagree with a claim decision, ask the service manager to review it. Describe what failed, when it failed and what the repair shop found. We answer written requests within five business days. If we cannot agree, an independent arbitration service is available to you free of charge.',
            ],
            'closing' => 'To open a claim or to ask a question about this policy, call {name} at {phone} or write to {email}. This document summarizes the written warranty you receive with your bill of sale; if the two differ, the written warranty applies.',
        ];
    }

    /** @return array{title: string, intro: string, facts: list<string>, split: array{string, string}, generic: list<string>, closing: string} */
    private static function tradeIn(): array
    {
        return [
            'title' => '{name} Trade-in and Appraisal Policy',
            'intro' => '{name} buys and accepts trade-in vehicles at its {city}, {province}, dealership, whether or not you buy from us. This document describes how an appraisal works, what we pay, which vehicles we can take and how a trade-in is credited on your purchase. It is the policy our appraisers follow at {name}, so you will get the same answer from any of them.',
            'facts' => [
                'How the appraisal works. An appraiser inspects the vehicle, takes it for a short test drive, checks the service records and compares it with recent auction results and local sales. The inspection takes about {am} minutes. You do not need an appointment, but arriving in the morning, before the lot gets busy, usually means a shorter wait.',
                'Trade-in bonus. When you buy a vehicle from {name} and trade in another one in the same transaction, we add a bonus to the appraised value. The trade-in bonus is ${bonus} for vehicles up to {amax} years old. Older vehicles are still welcome, but they are appraised at their market value without the bonus.',
                'Which vehicles we take. We accept cars, SUVs, minivans and light trucks with a clear title that have driven no more than {akm} km. Vehicles with a salvage or rebuilt title, with an open recall that makes them unsafe to drive, or with a lien that you cannot clear on the day of the sale have to be handled separately. Tell the appraiser about any of these in advance.',
                'Loans on your trade-in. If you still owe money on the vehicle, we contact your lender for a payout figure and pay the loan off for you. If the vehicle is worth more than the payout, the difference is credited to your purchase. If it is worth less, the remainder can be rolled into a new loan only when the lender approves it.',
            ],
            'split' => [
                'How long the offer lasts. Every appraisal is given to you as a written offer on a numbered form, and it does not depend on whether you buy a vehicle from us. We guarantee the appraised value for',
                '{av} days or {avkm} km of driving, whichever comes first. After that we repeat the inspection, because the market and the condition of the vehicle may have changed.',
            ],
            'generic' => [
                'What lowers an appraisal. Rust, accident repairs, a strong smell of smoke, worn tires, warning lights on the dashboard and missing keys all reduce the offer, because we have to fix them before the vehicle can be resold. A full set of service records, two keys and a clean interior usually raise it.',
                'Paperwork to bring. Bring the registration, a valid photo ID, the loan account number if there is a loan, and every key and remote you have. If the vehicle is registered to a company or to more than one person, the authorized signer or every owner must be present when the sale is completed.',
                'Taxes. In most provinces the sales tax on your next vehicle is charged only on the difference between its price and the value of your trade-in. The rules differ by province, and our finance team will show you the exact figure on the purchase agreement before you sign it.',
            ],
            'closing' => 'To book an appraisal or to ask a question about this policy, call {name} at {phone} or write to {email}. An appraisal is an offer to buy based on the condition of the vehicle that our appraiser sees; it is not a guarantee of a price over the phone.',
        ];
    }

    /** @return array{title: string, intro: string, facts: list<string>, split: array{string, string}, generic: list<string>, closing: string} */
    private static function financing(): array
    {
        return [
            'title' => '{name} Financing Guide',
            'intro' => '{name} in {city}, {province}, arranges financing for vehicle purchases through several Canadian lenders. This document explains the rates, the terms, the deposit and the credit requirements that apply to a {name} customer, and what you can expect during the approval. Rates and terms are quoted before you sign, and nothing in this document is a commitment to lend.',
            'facts' => [
                'Interest rates. Annual rates from {alo}% to {ahi}% are available on used vehicles, depending on your credit history, the age of the vehicle and the length of the loan. The lowest rates are reserved for applicants with a strong credit history and a steady income. We show you the rate, the total cost of borrowing and the payment on the purchase agreement before you sign.',
                'Loan terms. Terms run up to {mt} months. A longer term lowers the monthly payment but increases the total interest you pay and the time during which you owe more than the vehicle is worth. Vehicles older than eight years are limited to shorter terms, which our finance team will confirm for the vehicle that you choose.',
                'Credit requirements. Applicants with a credit score of {ms} or higher are normally approved with a standard deposit. Applicants below that score can still apply: we work with lenders who specialize in rebuilding credit, but the rate is higher and a larger deposit or a co-signer may be required.',
                'Early repayment. You may pay off the loan at any time without a penalty. Extra payments go first to interest accrued and then to the principal, which shortens the loan. Ask the lender for a payout statement, which is valid for the date written on it.',
            ],
            'split' => [
                'The deposit. Most approvals need a deposit so that the lender is not financing the full price of the vehicle. It is credited toward the purchase price, it is not an extra fee, and it is refunded in full if the lender declines the application. For a standard approval, the deposit we ask for is',
                '${dep}. Applicants with a very strong credit history may be asked for less, and the finance team will confirm the amount in writing before you pay anything.',
            ],
            'generic' => [
                'Documents for the application. Bring a valid driver\'s licence, your last two pay stubs or, if you are self-employed, your most recent tax assessment, proof of address and a void cheque for the pre-authorized payments. Applications with complete documents are usually answered within the same business day.',
                'Add-ons. Lenders and the dealership may offer optional products such as creditor insurance, extended warranty or tire and rim protection. These are never required to get a loan, and you can decline any of them. If you accept one, its cost is shown as a separate line on the purchase agreement.',
                'Your payment dates. The first payment is due about 30 days after delivery, and later payments follow on the same day of each month, weekly or every two weeks, depending on how you are paid. A missed payment can affect your credit report, so call the lender before the due date if you expect a problem.',
            ],
            'closing' => 'To start an application or to ask a question about this policy, call the finance team of {name} at {phone} or write to {email}. The rates and terms in this document are examples of what is generally available; the offer that you receive in writing is the one that counts.',
        ];
    }

    /** @return array{title: string, intro: string, facts: list<string>, split: array{string, string}, generic: list<string>, closing: string} */
    private static function service(): array
    {
        return [
            'title' => '{name} Service Department Guide',
            'intro' => 'The service department of {name} in {city}, {province}, maintains and repairs vehicles of every make, not only the ones sold here. This document gives the opening hours, the prices of routine work, the courtesy services and how to book. It is meant for customers who want to know what to expect before they bring a vehicle in.',
            'facts' => [
                'Opening hours. The service department is open Monday to Friday from {wo} to {wc}, and the cashier closes fifteen minutes later. Vehicles can be dropped off after hours through the key box at the front door, with the work order form that is stored next to it. We call you the next morning to confirm what is to be done.',
                'Routine work. A synthetic-blend oil and filter change costs ${oil} plus tax and includes a fluid top-up and a tire pressure check. Seasonal tire changes are charged per visit, not per tire. A multi-point inspection is free with any paid service, and written estimates are free for repairs that cost more than $200.',
                'Courtesy shuttle. Customers who leave a vehicle for a full day can use the courtesy shuttle, which takes you to your home or office within {sr} km of the dealership and picks you up when the work is done. Space is limited, so please ask for it when you book. Loaner vehicles are available for repairs that take more than one day, subject to insurance and a security deposit.',
            ],
            'split' => [
                'Weekend service. A smaller team works on Saturdays for oil changes, tire changes and diagnostic checks, but major repairs are scheduled during the week. The department is closed on Sundays and on public holidays. On Saturdays the service department is open from',
                '{so} to {sc}, and drop-offs without an appointment are accepted until one hour before closing.',
            ],
            'generic' => [
                'Booking. You can book by phone or at the service desk. Tell us the make, model and year of the vehicle, the mileage and the symptoms in as much detail as you can. For noises, tell us when they happen: when braking, turning or accelerating, and whether the engine is cold or warm. This helps the technician find the problem faster and keeps the estimate accurate.',
                'Parts and warranty on repairs. Repairs done at {name} are covered for 12 months or 20,000 km on parts and labour. We use manufacturer parts or equivalent parts of the same quality, and we keep the replaced parts for you to see on request. If a repair fails within the warranty period, bring the vehicle back and we will correct it at no charge.',
                'Estimates and approval. We never start work beyond the written estimate without your approval. If the technician finds an additional problem, the service advisor calls you, explains what was found, and waits for your decision before going further. You can decline any recommended work and still take the vehicle home after paying the diagnostic fee.',
                'Waiting area. The waiting room has free coffee, a wireless connection and a children\'s corner. Routine oil changes take about 45 minutes, and the advisor will tell you if the queue is longer. For longer jobs we recommend the shuttle or a drop-off.',
            ],
            'closing' => 'To book a service appointment, call {name} at {phone} or write to {email}. Prices in this document are valid at the time of writing and are confirmed by the advisor when you book.',
        ];
    }

    /** @return array{title: string, intro: string, facts: list<string>, split: array{string, string}, generic: list<string>, closing: string} */
    private static function returns(): array
    {
        return [
            'title' => '{name} Vehicle Return Policy',
            'intro' => '{name} in {city}, {province}, offers a return option on the used vehicles it sells, because buying a car is a big decision and some owners want time to be sure. This document explains who can return a vehicle, within what limits and how the refund is paid. It does not replace the written terms on your bill of sale; if they differ, the bill of sale applies.',
            'facts' => [
                'Who can return a vehicle. The return option applies to a used vehicle bought from the {city} showroom by an individual for personal use. Fleet and commercial purchases, wholesale sales and vehicles sold as is, which are clearly marked on the window sticker, are not eligible. The vehicle must be returned with its keys, manuals and original accessories.',
                'Restocking fee. A restocking fee of ${rf} is deducted from the refund to cover the cost of inspecting and preparing the vehicle for resale. The fee is waived when the vehicle is returned because of a mechanical problem that we confirm during the inspection.',
                'How the refund is paid. After the vehicle passes inspection, the refund is paid by the same method that was used for the purchase within {rbd} business days. Where the vehicle was financed, we cancel the loan with the lender and refund your deposit and any payments you made, less the restocking fee.',
            ],
            'split' => [
                'The return window. You can return the vehicle for a refund of the purchase price if it has not been damaged and you bring it back within',
                '{rd} days and have driven less than {rkm} km since delivery. Both limits apply, and the odometer reading on the delivery form is the starting point.',
            ],
            'generic' => [
                'Condition on return. The vehicle must be in the same condition as at delivery, apart from normal use. Accident damage, smoke or pet odours, stains, new dents and any modification are reasons for us to refuse the return or to deduct the cost of repair from the refund. We take pictures at delivery and again on return so that both sides agree on the condition.',
                'Trade-ins and add-ons. If you traded in a vehicle, you can have it back if it has not been sold, or receive its appraised value if it has. Add-ons such as a registered warranty or tire protection are refunded in proportion to the time that is left. Government fees and licence plates already registered in your name cannot be refunded.',
                'How to start a return. Call the sales manager as soon as you decide, do not wait for the last day, and book a time to bring the vehicle in. A return is never accepted by phone alone. The inspection takes about an hour, and the manager will explain the refund before you sign the return form.',
            ],
            'closing' => 'To start a return or to ask a question about this policy, call {name} at {phone} or write to {email}.',
        ];
    }
}
