/*
 * Tiny "i" help next to form labels, on every page.
 * A label opts in with data-help="What it is.|Example" (the part after "|" shows as "e.g."). Labels without it get help
 * from the glossary below when their text names a common ERP field (GSTIN, HSN, Credit days, Warehouse ...).
 * One fixed tip is shared by every icon so it is never clipped by a compact header's or card's overflow.
 */
(() => {
    'use strict';
    if (window.zoloFieldHelp) return;

    const GLOSSARY = {
        // Documents
        'date': 'Date the document is recorded on. Stock and accounts post on this date.|24-10-2026',
        'bill date': "Date printed on the supplier's invoice. GST input credit is claimed against this date.|24-10-2026",
        'invoice date': 'Date printed on the invoice.|24-10-2026',
        'entry date': 'Date the document enters your books. Stock and accounts post on this date.|Today',
        'due date': 'Last date to pay or collect without being overdue. Usually date + credit days.|23-11-2026',
        'reference': 'Number that identifies this document. Leave blank to number it automatically.|SAL-00012',
        'reference no': 'Number that identifies this document. Leave blank to number it automatically.|SAL-00012',
        'our bill no': 'Your own number for this document, given by the Series. Leave blank to auto-number.|PUR-00002',
        'supplier bill no': "Invoice number printed on the supplier's bill. Used to match GSTR-2B.|SMF/1187",
        'supplier invoice no': "Invoice number printed on the supplier's bill. Used to match GSTR-2B.|SMF/1187",
        'customer po': "The customer's purchase order number, printed on your invoice.|PO-4471",
        'order no': 'Purchase or sales order this document belongs to.|PO-00031',
        'series': 'Numbering series that gives the document number.|Purchase → PUR-00001',
        'voucher no': 'Number of the accounting voucher.|JV-00045',
        'voucher type': 'Kind of entry: Payment, Receipt, Contra, Journal, Sales or Purchase.|Payment',
        'status': 'Where the document stands in its life cycle.|Completed',
        'sale status': 'Whether the sale is completed, pending or a draft.|Completed',
        'purchase status': 'Whether the goods were received, partly received, pending or ordered.|Received',
        'payment status': 'Paid, partly paid or due, worked out from payments against the document.|Partial',
        // Parties
        'party': 'Customer or supplier this document is with.|Sri Murugan Flexi Packs',
        'customer': 'Who you sell to. Their GSTIN and state decide the GST type.|Thulasi Organic Store',
        'supplier': 'Who you buy from. Their GSTIN and state decide the GST type.|Sri Murugan Flexi Packs',
        'supplier name': 'Name you call the supplier by in lists and search.|Sri Murugan Flexi Packs',
        'customer name': 'Name you call the customer by in lists and search.|Thulasi Organic Store',
        'company name': 'Registered legal name printed on documents.|Sri Murugan Flexi Packs Pvt Ltd',
        'company / legal name': 'Registered legal name printed on documents.|Sri Murugan Flexi Packs Pvt Ltd',
        'print name': 'Name printed on invoices if different from the legal name.|SMF Packs',
        'contact person': 'Person you deal with at this party.|R. Murugan',
        'customer group': 'Group that sets the price list or discount for these customers.|Wholesale',
        'price group': 'Price list used for this customer.|Distributor price',
        'agent': 'Broker or agent who brought this business; used for commission reports.|K. Selvam',
        'agent / broker': 'Broker or agent who brought this business; used for commission reports.|K. Selvam',
        'area': 'Sales area or route, for area-wise reports.|Erode town',
        'biller': 'Branch or person shown as the seller on the invoice.|Main counter',
        // GST and tax
        'gstin': '15-character GST number. First two digits are the state code.|33AAPFS9902L1ZM',
        'gstin / vat no': '15-character GST number. First two digits are the state code. Leave blank if unregistered.|33AAPFS9902L1ZM',
        'gst number': '15-character GST number. First two digits are the state code.|33AAPFS9902L1ZM',
        'vat number': 'Tax registration number of the party.|33AAPFS9902L1ZM',
        'pan': '10-character income-tax PAN. Characters 3-12 of a GSTIN.|AAPFS9902L',
        'hsn': 'HSN code of the goods; sets the GST rate and is printed on invoices.|17019990',
        'hsn code': 'HSN code of the goods; sets the GST rate and is printed on invoices.|17019990',
        'item hsn': 'HSN code of the goods; sets the GST rate and is printed on invoices.|17019990',
        'sac': 'Service accounting code for services under GST.|996511',
        'place of supply': 'State where the supply takes place. Same state as your company = CGST+SGST, another state = IGST.|33 · Tamil Nadu',
        'gst place of supply': 'State where the supply takes place. Same state as your company = CGST+SGST, another state = IGST.|33 · Tamil Nadu',
        'rcm': 'Reverse charge: you pay the GST instead of the supplier and claim it back.|Goods transport (GTA) freight',
        'reverse charge': 'Reverse charge: you pay the GST instead of the supplier and claim it back.|Goods transport (GTA) freight',
        'reverse charge (rcm)': 'Reverse charge: you pay the GST instead of the supplier and claim it back.|Goods transport (GTA) freight',
        'tax': 'GST rate applied to this line or item.|18%',
        'tax rate': 'GST rate applied to this line or item.|18%',
        'product tax': 'GST rate of the item.|5%',
        'tax method': 'Exclusive = GST added on top of the price. Inclusive = price already contains GST.|Exclusive',
        'tax classification': 'GST treatment of the whole document.|GST • Multiple rates',
        'order tax': 'Extra tax applied on the whole bill total.|0',
        // Items and stock
        'product': 'Item being bought, sold or counted.|Palm Sugar 100g',
        'product name': 'Name shown in search, bills and reports.|Palm Sugar 100g',
        'product code': 'Short unique code; can be scanned as a barcode.|PS-100',
        'code': 'Short unique code used to search and scan.|PS-100',
        'product type': 'Standard = stocked item, Combo = made of other items, Digital/Service = no stock.|Standard',
        'barcode symbology': 'Barcode format printed on labels.|Code 128',
        'category': 'Group used for filters and reports.|Sweet Soil finished goods',
        'brand': 'Brand of the item, for filters and reports.|Sweet Soil',
        'unit': 'Unit the quantity is counted in.|Pieces',
        'product unit': 'Base unit stock is kept in.|Pieces',
        'purchase unit': 'Unit you buy in; converted to the base unit for stock.|Box of 50',
        'sale unit': 'Unit you sell in; converted to the base unit for stock.|Pieces',
        'quantity': 'How many units.|100',
        'qty': 'How many units.|100',
        'alert quantity': 'Stock level that triggers a low-stock alert.|20',
        'cost': 'Your buying cost per unit, before GST.|45.00',
        'product cost': 'Your buying cost per unit, before GST.|45.00',
        'price': 'Selling price per unit.|80.00',
        'product price': 'Selling price per unit.|80.00',
        'rate': 'Price per unit on this line.|3.50',
        'mrp': 'Maximum retail price printed on the pack.|99.00',
        'batch mrp': 'MRP printed on this batch.|99.00',
        'batch': 'Lot number printed on the pack; used for expiry and recalls.|SS-PS-2610A',
        'batch no': 'Lot number printed on the pack; used for expiry and recalls.|SS-PS-2610A',
        'lot': 'Lot or batch number.|SS-PS-2610A',
        'lot (exact)': 'Exact lot number to show. Type __unbatched__ for stock without a lot.|SS-PS-2610A',
        'expiry date': 'Last date the batch can be sold.|31-03-2027',
        'expired date': 'Last date the batch can be sold.|31-03-2027',
        'manufacturing date': 'Date the batch was made.|01-10-2026',
        'warehouse': 'Godown where stock is added or taken from.|Main godown',
        'godown': 'Godown where stock is added or taken from.|Main godown',
        'warehouse / godown': 'Godown where stock is added or taken from.|Main godown',
        'from warehouse': 'Godown the stock leaves.|Main godown',
        'to warehouse': 'Godown the stock arrives at.|Shop godown',
        'variant': 'Size, colour or pack variant of the item.|100g',
        'imei or serial numbers': 'Serial numbers of individually tracked units, comma separated.|SN1001, SN1002',
        // Money
        'payment': 'Cash = paid now. Credit = pay later within the credit days.|Credit',
        'payment method': 'How the money moved.|Bank transfer',
        'paying method': 'How the money moved.|Bank transfer',
        'paid by': 'How the money moved.|Cash',
        'amount': 'Money amount in rupees.|1,500.00',
        'paid amount': 'Amount paid now; the rest stays due.|5,000.00',
        'paying amount': 'Amount handed over; change is worked out from it.|2,000.00',
        'recieved amount': 'Amount received from the customer.|2,000.00',
        'received amount': 'Amount received from the customer.|2,000.00',
        'discount': 'Reduction in price, in rupees or %.|50.00',
        'order discount': 'Discount on the whole bill.|100.00',
        'shipping cost': 'Freight or delivery charge added to the bill.|250.00',
        'freight': 'Transport charge for this document.|250.00',
        'grand total': 'Final amount including GST, charges and round off.|16,378.40',
        'credit days': 'Days the party gets to pay; sets the due date.|30',
        'credit limit': 'Most the party may owe at a time. 0 = no limit.|50,000',
        'opening balance': 'Amount owed when you start using the software.|12,500.00',
        'cash discount %': 'Discount offered for paying early.|2',
        'cash discount within days': 'Pay within these days to get the cash discount.|7',
        'account': 'Bank or cash account the money goes through.|HDFC Current A/c',
        'ledger': 'Account head the amount is posted to.|Purchase A/c',
        'debit': 'Amount debited: assets and expenses go up.|5,000.00',
        'credit': 'Amount credited: liabilities and income go up.|5,000.00',
        'narration': 'Short note explaining the entry; printed in the ledger.|Being freight paid to KPN',
        'cheque no': 'Number of the cheque given or received.|004512',
        'financial year': 'April to March year the entry belongs to.|2026-27',
        // Notes and logistics
        'note': 'Free text kept with the document.|Delivered at back gate',
        'notes': 'Free text kept with the document.|Delivered at back gate',
        'remarks': 'Free text kept with the document.|Delivered at back gate',
        'sale note': 'Note printed on the invoice for the customer.|Thank you for your business',
        'staff note': 'Internal note, not printed.|Call before delivery',
        'transporter': 'Transport company carrying the goods.|KPN Parcel Service',
        'transport name': 'Transport company carrying the goods.|KPN Parcel Service',
        'vehicle number': 'Registration number of the vehicle.|TN 33 AB 1234',
        'lr no': 'Lorry receipt number from the transporter.|LR-88213',
        'lr date': 'Date on the lorry receipt.|24-10-2026',
        'station to': 'Destination town of the consignment.|Coimbatore',
        'bale no': 'Number marked on the bale.|B-114',
        'no of bales': 'How many bales in the consignment.|4',
        // Contact
        'phone': 'Mobile or landline number.|9410988392',
        'phone number': 'Mobile or landline number.|9410988392',
        'mobile': 'Mobile number.|9410988392',
        'whatsapp': 'WhatsApp number for sending documents.|9410988392',
        'email': 'Email address for documents and reminders.|accounts@example.com',
        'address': 'Street address printed on documents.|18, SIDCO Industrial Estate',
        'city': 'Town or city.|Tiruppur',
        'state': 'State of the address; decides CGST+SGST or IGST.|Tamil Nadu',
        'pin code': '6-digit postal PIN code.|641603',
        'postal code': '6-digit postal PIN code.|641603',
        'country': 'Country of the address.|India',
        // Document headers
        'customer po / ref': "The customer's purchase order or reference number, printed on your invoice.|PO-4471",
        'party details': 'GSTIN, address and standard credit days read from the party master.|33AAPFS9902L1ZM · Tiruppur',
        'items': 'Product = stock goods. Service = no stock (freight, labour). Mixed = both on one document.|Product',
        'terms': 'Credit days for this document; due date = date + days.|30',
        'standard remarks / purchase terms': "Remarks filled into every bill from this supplier.|Goods at buyer's risk after dispatch",
        'select product': 'Type a name or code, or scan a barcode, to add an item.|Palm Sugar 100g',
        'attach document': 'Scan or PDF kept with this record.|supplier-bill.pdf',
        'next follow-up': 'Date to call the party back about this quotation.|31-10-2026',
        'choose your date': 'Dates included in the list.|01-10-2026 to 31-10-2026',
        'choose warehouse': 'Show only this godown, or all.|Main godown',
        // Masters
        'name': 'Name shown in lists, search and documents.|Thulasi Organic Store',
        'logo / photo': 'Image shown on the party card. Optional.|logo.png',
        'also a customer': 'Also create this party as a customer, so you can sell to them too.|A distributor who also supplies you',
        'both customer and supplier': 'Also create this party as a supplier, so you can buy from them too.|A distributor who also supplies you',
        'whatsapp number': 'WhatsApp number for sending documents.|9410988392',
        'gstin / tax number': '15-character GST number. First two digits are the state code. Leave blank if unregistered.|33AAPFS9902L1ZM',
        'opening balance (due)': 'Amount the customer owes you when you start using the software.|12,500.00',
        'initial deposit': 'Advance the customer has already paid you.|5,000.00',
        'search alias': 'Other names the party is known by, so search finds them.|Thulasi, TOS',
        'new rate name': 'Name of the GST rate as it appears in pick lists.|GST 18%',
        'type': 'Kind of record.|Standard',
        'gst %': 'Total GST rate; split into CGST+SGST within the state, IGST outside.|18',
        'cess %': 'Extra compensation cess on top of GST, for notified goods only.|12',
        'effective from': 'Date from which this rate applies.|01-04-2026',
        // Report filters
        'from': 'First date included.|01-10-2026',
        'to': 'Last date included.|31-10-2026',
        'date range': 'Dates included in the list.|01-10-2026 to 31-10-2026',
        'start date': 'First date included.|01-04-2026',
        'end date': 'Last date included.|31-03-2027',
        'from date': 'First date included.|01-04-2026',
        'to date': 'Last date included.|31-03-2027',
        'starting date': 'First date included.|01-10-2026',
        'ending date': 'Last date included.|31-10-2026',
        'as of date': 'Balances are shown as they stood at the end of this date.|31-03-2027',
        'follow-up from': 'Show quotations whose follow-up falls on or after this date.|01-10-2026',
        'follow-up to': 'Show quotations whose follow-up falls on or before this date.|31-10-2026',
        'based on': 'Which date or field the report groups by.|Challan date',
        'select account': 'Ledger whose entries you want to see.|HDFC Current A/c',
        'search companies': 'Type part of a company name or code to filter the list.|Sweet',
        // Accounting
        'account code': 'Unique number of the ledger; it decides where the ledger sits in the chart. 1xxx assets, 2xxx liabilities, 3xxx equity, 4xxx income, 5xxx+ expenses.|1050',
        'account name': 'Name of the ledger as it shows in vouchers and reports.|Petty Cash - Branch A',
        'account type': 'Asset = what you own, Liability = what you owe, Equity = capital, Revenue = income, Expense = costs. Decides Balance Sheet or P&L.|Asset',
        'sub-type': 'Finer group inside the type, used to group reports. Lower case, words joined by _.|cash, bank, operating_expense',
        'parent account': 'Ledger this one sits under in the chart. Leave blank to make it a top-level header.|1000 - Current Assets',
        'control / role': 'Special role of the ledger. Cash and Bank show in payment pick lists; Receivable and Payable hold party balances.|Bank Account',
        'description': 'Short note about this record. Optional.|Cash float kept at Branch A',
        'description / memo': 'What the journal entry is for; printed in the ledger.|Being depreciation for October',
        'voucher series': 'Numbering series that gives the voucher number. [+] adds a new series.|Payment → PV-00001',
        'vch no': 'Voucher number. Filled from the series; change it only to match a paper voucher.|PV-00045',
        'gst nature': 'GST treatment of this voucher. Leave Not Applicable for entries with no GST.|Taxable',
        'cheque / ref no': 'Cheque, UTR or UPI reference of the payment.|004512',
        'cheque date': 'Date written on the cheque.|24-10-2026',
        'cheque number': 'Number printed on the cheque.|004512',
        'general narration / remarks': 'Short note explaining the whole voucher; printed in the ledger.|Being rent paid for October',
        'series code / name': 'Short name of the numbering series.|Payment Voucher',
        'next number': 'Number the next voucher in this series will get.|46',
        'padding (digits)': 'Digits the number is padded to with zeros.|5 → 00046',
        'title / short name': 'Short name you pick the remark by.|Rent',
        'remark text': 'Text filled into the narration when this remark is picked.|Being rent paid for the month',
        'reference type': 'Kind of document the journal entry came from.|Manual',
        'reversal date': 'Date the reversing entry is posted on.|24-10-2026',
        'reason': 'Why this is being done; kept in the audit trail.|Wrong ledger picked',
        'reason for replacement': 'Why the document is being replaced; kept in the audit trail.|Rate typed wrong',
        'cancellation date': 'Date the cancellation is posted on.|24-10-2026',
        'from account': 'Account the money leaves.|Cash in hand',
        'to account': 'Account the money arrives in.|HDFC Current A/c',
        'account no': 'Bank account number, or your own number for a cash account.|50200012345678',
        'initial balance': 'Balance in the account on the day you start using the software.|25,000.00',
        'opening balance (rs.)': 'Balance in the ledger on the day you start using the software.|25,000.00',
        'settlement account': 'Cash or bank account the payment goes through.|HDFC Current A/c',
        'paying account': 'Cash or bank account the money goes out of.|Cash in hand',
        'paid outflow amount': 'Amount paid out now.|1,500.00',
        'payment date': 'Date the money moved.|24-10-2026',
        'payment note': 'Note kept with the payment.|Paid via NEFT',
        'payment receiver': 'Person who collected the money.|Ravi',
        'expense category': 'Group the expense is reported under.|Electricity',
        'income category': 'Group the income is reported under.|Scrap sale',
        'sale reference': 'Sales bill this entry belongs to.|SAL-00012',
        'purchase reference': 'Purchase bill this entry belongs to.|PUR-00007',
        'select type': 'Kind of entry to record.|Expense',
        'sale reference no': 'Sales bill number.|SAL-00012',
        'gift card': 'Gift card the customer pays with.|GC-1001',
        'cash received': 'Cash handed over by the customer; change is worked out from it.|2,000.00',
        'currency & exchange rate': 'Currency of the bill and its rate to your base currency.|USD @ 83.20',
        // Masters
        'title': 'Name shown in pick lists.|Sweet Soil',
        'brand title': 'Name of the brand, for filters and reports.|Sweet Soil',
        'category name': 'Name of the item group.|Palm sugar',
        'parent category': 'Group this category sits under. Leave blank for a top-level group.|Sweeteners',
        'image': 'Picture shown in lists. Optional.|palm-sugar.jpg',
        'item group default hsn / sac': 'HSN/SAC filled into new items of this category.|17019990',
        'default hsn': 'HSN filled into new items of this category.|17019990',
        'upload csv file': 'CSV file in the sample format; download the sample first.|products.csv',
        'upload file': 'File to import.|attendance.csv',
        'base unit': 'Smaller unit this one is made of. Leave blank if this is a base unit.|Pieces',
        'operator': 'How to convert to the base unit: * multiplies, / divides.|*',
        'operation value': 'Number used with the operator to convert to the base unit.|12 (1 Dozen = 12 Pieces)',
        'product with': 'Show items with or without stock.|Stock',
        'stock': 'Filter by stock on hand.|In stock',
        'attach file': 'Scan, photo or PDF kept with this record.|invoice.pdf',
        'add product': 'Type a name or code, or scan a barcode, to add an item.|Palm Sugar 100g',
        'profit margin type': 'Margin as a percentage of cost or a flat rupee amount; sets the price from cost.|Percentage',
        'profit margin': 'Margin added on cost to work out the selling price.|25',
        'wholesale price': 'Price for wholesale customers.|70.00',
        'negative stock': 'Allow billing this item when stock is short. Stock goes below zero until the purchase is entered.|Off',
        'gst rate manage': 'Pick the GST rate, or manage the list of rates.|GST 5%',
        'hsn / sac': 'HSN code for goods or SAC for services; sets the GST rate.|17019990',
        'hsn / sac code': 'HSN code for goods or SAC for services; sets the GST rate.|17019990',
        'gst rate': 'GST rate of the item.|5%',
        'warranty': 'How long the maker repairs or replaces the item.|1 year',
        'guarantee': 'How long you promise the item works or is replaced.|6 months',
        'option': 'Kind of variation, such as size or colour.|Size',
        'value': 'The amount or option value.|100g, 250g, 500g',
        'promotional price': 'Lower price charged during the promotion.|69.00',
        'promotion starts': 'First day of the promotional price.|01-11-2026',
        'promotion ends': 'Last day of the promotional price.|15-11-2026',
        'tax name': 'Name of the tax as it shows in pick lists.|GST 5%',
        'rate(%)': 'Tax rate in percent.|5',
        'daily sale objective': 'Units you aim to sell each day; shown against actual sales.|50',
        'variant id': 'Variant of the item on this line.|100g',
        'batch number': 'Lot number printed on the pack; used for expiry and recalls.|SS-PS-2610A',
        'lot / batch': 'Lot or batch the stock comes from.|SS-PS-2610A',
        'imei / serial numbers': 'Serial numbers of individually tracked units, comma separated.|SN1001, SN1002',
        'item discount': 'Discount on this line, in rupees.|10.00',
        'existing batch id': 'Batch already in stock to add this quantity to. Leave blank for a new batch.|SS-PS-2610A',
        'manufacturing date (new batch)': 'Date the new batch was made.|01-10-2026',
        'line weight': 'Weight of this line, used to share freight by weight.|25 kg',
        'manual freight allocation': 'Freight amount charged to this line, overriding the automatic share.|120.00',
        'unit cost': 'Cost per unit.|45.00',
        'unit price': 'Price per unit.|80.00',
        'unit discount': 'Discount per unit.|5.00',
        'price option': 'Which price list the line uses.|Wholesale',
        'tax number': 'GST or tax registration number.|33AAPFS9902L1ZM',
        'name / contact person': 'Person you deal with at this party.|R. Murugan',
        'company / trade name': 'Name of the business as it trades.|Sri Murugan Flexi Packs',
        'street address': 'Street address printed on documents.|18, SIDCO Industrial Estate',
        'postal / pin code': '6-digit postal PIN code.|641603',
        'pincode': '6-digit postal PIN code.|641603',
        'sundry name': 'Name of the bill charge or deduction.|Freight',
        'nature': 'Whether the charge is added to or taken off the bill.|Additive',
        'calculation type': 'Fixed amount, or a percentage of the bill.|Percentage',
        'default value': 'Value filled in when the field or charge is used.|2',
        'gst tax rate (%)': 'GST charged on this charge.|18',
        'gst rate (%)': 'GST rate in percent.|18',
        'accounting ledger head': 'Ledger the charge is posted to.|Freight Inward',
        'sale type name': 'Name of the sale type.|Local sale - Taxable',
        'purchase type name': 'Name of the purchase type.|Local purchase - Taxable',
        'tax nature': 'GST treatment: taxable, exempt, nil rated, export and so on.|Taxable',
        'sales ledger account': 'Income ledger the sales of this type post to.|Sales - Local',
        'purchase ledger account': 'Expense ledger the purchases of this type post to.|Purchase - Local',
        'agent name': 'Name of the agent or broker.|K. Selvam',
        'agent code': 'Short code of the agent.|AG-01',
        'commission rate (%)': 'Commission paid on sales through this agent.|2',
        'commission payable account': 'Ledger the commission owed to the agent is posted to.|Commission Payable',
        'area name': 'Name of the sales area or route.|Erode town',
        'area code': 'Short code of the area.|ERD',
        'remark title': 'Short name you pick the remark by.|Freight terms',
        'applicable to': 'Documents this remark can be used on.|Sales',
        'remark content': 'Text filled into the document when this remark is picked.|Freight extra at actuals',
        'standard remark': 'Ready-made remark to fill in.|Freight extra at actuals',
        'series type': 'Kind of document this series numbers.|Sales',
        'series name / code': 'Short name of the numbering series.|Sales Main',
        'prefix': 'Text before the number.|SAL-',
        'suffix': 'Text after the number.|/26-27',
        'start / next no': 'Number the next document gets.|1',
        'digits (zero padding)': 'Digits the number is padded to with zeros.|5 → 00001',
        'next no': 'Number the next document gets.|13',
        // Bill logistics and notes
        'transporter name': 'Transport company carrying the goods.|KPN Parcel Service',
        'station to / destination': 'Destination town of the consignment.|Coimbatore',
        'no of bales / packages': 'How many bales or packages in the consignment.|4',
        'no of bundles': 'How many bundles in the consignment.|2',
        'vehicle no': 'Registration number of the vehicle.|TN 33 AB 1234',
        'lr no / consignment note': 'Lorry receipt or consignment note number from the transporter.|LR-88213',
        'order no / purchase order': 'Purchase order this bill is against.|PO-00031',
        'freight / transport charge': 'Transport charge added to this bill.|250.00',
        'bill discount': 'Discount on the whole bill, in rupees.|100.00',
        'bill remarks & notes': 'Free text kept with the bill.|Delivered at back gate',
        'custom remarks / notes': 'Free text kept with the document.|Delivered at back gate',
        'attach supplier invoice': "Scan or PDF of the supplier's bill.|supplier-bill.pdf",
        'document': 'Document this applies to.|Sales invoice',
        'document reference': 'Number of the document.|SAL-00012',
        'courier': 'Courier or transport company.|Professional Couriers',
        'delivered by': 'Person who delivered the goods.|Ravi',
        'received by': 'Person who received the goods.|Murugan',
        'sms template': 'Ready-made message to send.|Bill ready',
        'message': 'Text of the message.|Your bill SAL-00012 is ready',
        'order discount type': 'Discount on the bill as a flat amount or a percentage.|Flat',
        'order discount value': 'Discount amount or percentage.|100',
        'currency': 'Currency of the amounts.|INR',
        'plan name': 'Name of the instalment plan.|6-month plan',
        'additional amount': 'Extra charge added to the instalment plan.|500.00',
        'total amount': 'Total to be paid.|12,500.00',
        'down payment': 'Amount paid upfront.|2,500.00',
        'months': 'Number of monthly instalments.|6',
        'due': 'Amount still to be paid.|1,200.00',
        'item': 'Item this applies to.|Palm Sugar 100g',
        'details': 'Free text with the details.|Two packs torn',
        'serial / piece id': 'Serial or piece number of the unit.|SN1001',
        // Promotions and loyalty
        'card no': 'Number of the gift card.|GC-1001',
        'user': 'User this record belongs to.|Ravi',
        'coupon code': 'Code the customer types to get the discount.|DIWALI10',
        'minimum amount': 'Bill must be at least this much for the coupon to work.|500',
        'points': 'Reward points to add.|50',
        'percentage(%)': 'Discount or markup in percent for this group.|5',
        'discount plan': 'Name of the discount scheme.|Diwali offer',
        'applicable for': 'Items the discount applies to.|All products',
        'valid from': 'First day the discount works.|01-11-2026',
        'valid till': 'Last day the discount works.|15-11-2026',
        'discount type': 'Flat amount or percentage.|Percentage',
        'minimum qty': 'Least quantity for the discount to apply.|1',
        'maximum qty': 'Most quantity the discount applies to.|100',
        'sold amount per point': 'Sales amount that earns one point.|100',
        'minimum sold amount to get point': 'Bill must be at least this much to earn points.|500',
        'point expiry duration': 'How long points stay valid.|12',
        'duration type': 'Unit of the expiry duration.|Month',
        'redeem amount per unit point': 'Rupee value of one point when redeemed.|1',
        'minimum order total to redeem points': 'Bill must be at least this much to use points.|500',
        'minimum redeem point': 'Least points that can be used at once.|50',
        'maximum redeem point per order': 'Most points that can be used on one bill.|500',
        // Bookings
        'warehouse / branch': 'Branch the booking is for.|Main counter',
        'booking date': 'Date of the booking.|28-10-2026',
        'time slot': 'Time of the booking.|7:00 pm',
        'service / purpose': 'What the booking is for.|Birthday dinner',
        'table': 'Table to keep for the booking. Optional.|T4',
        'notes / customer requests': 'Special requests from the customer.|Window seat',
        'number of person': 'How many people the table seats.|4',
        // People and HR
        'username': 'Login name used to sign in.|ravi.sales',
        'password': 'Password used to sign in. At least 6 characters.|••••••',
        'current password': 'Password you sign in with now.|••••••',
        'new password': 'New password. At least 6 characters.|••••••',
        'confirm password': 'Type the new password again.|••••••',
        'role': 'Permission set the user gets.|Sales staff',
        'employee': 'Employee this entry is for.|Ravi',
        'select employee': 'Employee this entry is for.|Ravi',
        'staff id': 'Your own ID number for the employee.|EMP-012',
        'basic salary': 'Monthly basic pay.|15,000',
        'department': 'Department the employee works in.|Packing',
        'shift': 'Working hours the employee follows.|General 9-6',
        'designation': 'Job title.|Supervisor',
        'start time': 'Shift starts at.|9:00 am',
        'end time': 'Shift ends at.|6:00 pm',
        'grace in (min)': 'Minutes late allowed before marking late.|10',
        'grace out (min)': 'Minutes early allowed before marking early leaving.|10',
        'attendance device date format': 'Date format in the file from the attendance machine.|d/m/Y',
        'checkin': 'Time the employee came in.|9:05 am',
        'checkout': 'Time the employee left.|6:10 pm',
        'default checkin': 'Usual in time, filled in by default.|9:00 am',
        'default checkout': 'Usual out time, filled in by default.|6:00 pm',
        'recurring': 'Repeat this holiday every year.|Yes',
        'region': 'Region or branch the holiday applies to.|Tamil Nadu',
        'hours': 'Number of overtime hours.|2',
        'leave type': 'Kind of leave.|Casual leave',
        'annual quota': 'Days of this leave allowed in a year.|12',
        'paid or unpaid': 'Whether salary is paid for this leave.|Paid',
        'carry forward limit': 'Unused days that move to next year.|5',
        'month': 'Month of the payroll.|October 2026',
        'salary amount': 'Salary for the month.|15,000',
        'expense': 'Expenses to reimburse.|500',
        'sale commission': 'Commission earned on sales.|1,200',
        'total': 'Total amount.|16,700',
        'method': 'How the salary is paid.|Bank transfer',
        'transactions': 'Payments made against this payroll.|1',
        'reminder date': 'Date to remind you.|31-10-2026',
        // Production
        'select product to edit attributes': 'Item whose attributes you want to change.|Palm Sugar 100g',
        'bom version': 'Recipe version to produce with.|v2',
        'bom code': 'Code of the recipe (bill of materials).|BOM-PS-100',
        'planned qty': 'Quantity you plan to produce.|500',
        'business date': 'Date the production is posted on.|24-10-2026',
        'output product': 'Item the recipe produces.|Palm Sugar 100g',
        'output qty': 'Quantity one batch of the recipe produces.|100',
        'output unit': 'Unit of the output quantity.|Pieces',
        'effective date': 'Date from which this recipe is used.|01-10-2026',
        'components ingredients': 'Raw materials and packing used per batch.|Palm sugar 10 kg, pouch 100 pcs',
        // Compliance setup
        'party gstin': 'GSTIN of the party.|33AAPFS9902L1ZM',
        'approve above': 'Documents above this amount need approval.|50,000',
        'approve after days': 'Documents back-dated by more than these days need approval.|3',
        'expired / damaged returns go to': 'Godown where expired or damaged returns are kept.|Damage godown',
        'channel': 'How the message is sent.|WhatsApp',
        'sender address / phone': 'Number or address messages are sent from.|9410988392',
        'twilio account sid': 'Account SID from the Twilio console.|AC1234…',
        'twilio auth token': 'Auth token from the Twilio console.|••••••',
        'whatsapp content sid': 'Content template SID from Twilio for WhatsApp.|HX1234…',
        'profile name': 'Name of this print profile.|A5 dot matrix',
        'format': 'Paper or print format.|A5',
        'paper width (mm)': 'Width of the paper in millimetres.|80',
        'lines per page': 'Lines printed before a new page.|66',
        'text columns': 'Characters per line on a dot-matrix printer.|80',
        'copy label': 'Text printed on each copy.|Original for recipient',
        // WhatsApp and SMS
        'permanent access token': 'Permanent token from Meta Business settings.|EAAG…',
        'phone number id': 'Phone number ID from the WhatsApp Business dashboard.|1098…',
        'business account id': 'WhatsApp Business account ID from Meta.|2109…',
        'receiver': 'Number the message goes to.|9410988392',
        'template': 'Approved message template to send.|bill_ready',
        'content': 'Text of the message. Placeholders are filled in when sent.|Dear [name], your bill is ready',
        'gateway': 'SMS provider you use.|Twilio',
        'token': 'API token given by the provider.|••••••',
        'caller id': 'Number calls or SMS show as coming from.|9410988392',
        'sender id': 'Approved 6-letter sender ID.|SWTSOL',
        'twilio number': 'Your Twilio phone number.|+1 415 555 0100',
        'mode': 'Sandbox for testing, Live for real payments.|Live',
        // Company and settings
        'display name (printed large)': 'Name printed large at the top of documents.|Sweet Soil',
        'display name': 'Name shown in the app and printed large on documents.|Sweet Soil',
        'legal name': 'Registered legal name printed on documents.|Sweet Soil Foods Pvt Ltd',
        'trade name': 'Trade name as on the GST certificate.|Sweet Soil',
        'short code': 'Short code of the company, used in numbers and pickers.|SSF',
        'group': 'Group of companies this one belongs to.|Sweet Soil Group',
        'group name': 'Name of the group of companies.|Sweet Soil Group',
        'logo': 'Company logo, PNG or JPG up to 1 MB.|logo.png',
        'new logo': 'New logo, PNG or JPG up to 1 MB. Leave blank to keep the current one.|logo.png',
        'logo (png or jpg, up to 1 mb)': 'Company logo printed on documents.|logo.png',
        'website': 'Website address.|www.example.com',
        'gst type': 'Regular, composition or unregistered; decides how GST is billed.|Regular',
        'base currency': 'Currency your books are kept in.|INR',
        'industry': 'Line of business; sets suitable defaults.|FMCG',
        'business type': 'Trader, manufacturer or service; sets suitable defaults.|Trader',
        'time zone': 'Time zone dates and times are shown in.|Asia/Kolkata',
        'financial year starts': 'First day of the accounting year.|01-04-2026',
        'financial year ends': 'Last day of the accounting year.|31-03-2027',
        'type the short code to confirm': 'Type the short code shown above to confirm.|SSF',
        'registered address': 'Address on the GST certificate.|18, SIDCO Industrial Estate, Erode',
        'licence line (iec, fssai, drug licence…)': 'Licence numbers printed on invoices.|FSSAI 12422999000123',
        'dispatch from (if not the registered address)': 'Address goods are sent from, if different.|Godown, Perundurai',
        'bank name': 'Bank printed on invoices for payment.|HDFC Bank',
        'ifsc': '11-character bank branch code.|HDFC0001234',
        'branch': 'Bank branch.|Erode Main',
        'upi id': 'UPI ID printed for payment.|sweetsoil@hdfcbank',
        'signature caption': 'Text above the signature.|For Sweet Soil Foods',
        'declaration': 'Declaration printed at the foot of invoices.|We declare that this invoice shows the actual price',
        'terms & conditions (one per line)': 'Terms printed on invoices, one per line.|Goods once sold will not be taken back',
        'kind': 'Kind of entry.|Goods',
        'quick select / auto-fill currency': 'Pick a currency to fill in its code and symbol.|US Dollar',
        'symbol': 'Symbol shown before amounts.|$',
        'exchange rate': 'Value of one unit of this currency in your base currency.|83.20',
        'system title': 'Name shown in the browser tab and login page.|zoloERP',
        'system logo': 'Logo shown on the login page and sidebar.|logo.png',
        'favicon': 'Small icon in the browser tab.|favicon.png',
        'vat registration number': 'Your GST or VAT number.|33AAPFS9902L1ZM',
        'digits after deciaml point': 'Decimals shown in amounts.|2',
        'show expiry alerts for products before (days)': 'Days before expiry to start alerting.|30',
        'developed by': 'Text shown in the footer.|zoloERP',
        'default profit margin (%)': 'Margin used to suggest prices for new items.|25',
        'font css': 'CSS that loads a custom font.|@import url(...)',
        'css for auth pages (login/registration/forgot password/verification)': 'Extra CSS for the login pages.|body { background: #fff }',
        'pos page css': 'Extra CSS for the POS screen.|.pos-btn { font-size: 14px }',
        'custom css/styles': 'Extra CSS for every page.|.card { border-radius: 8px }',
        'app key': 'Key that encrypts app data. Do not change on a live system.|base64:…',
        'mail driver': 'How mail is sent.|smtp',
        'mail host': 'SMTP server address.|smtp.gmail.com',
        'mail port': 'SMTP port.|587',
        'mail address': 'Address mail is sent from.|accounts@example.com',
        'mail from name': 'Name mail is sent from.|Sweet Soil Accounts',
        'encryption': 'Mail encryption.|tls',
        'displayed number of product row': 'Rows of items shown on the POS screen.|3',
        'language code (e.g., en)': 'Short language code.|ta',
        'language name (e.g., english)': 'Language name shown in the picker.|Tamil',
        'invoice type': 'Kind of invoice this template prints.|Tax invoice',
        'template name': 'Name of the template.|A4 GST invoice',
        'numbering type': 'How invoice numbers are made.|Sequential',
        'number of digit (min-6, max-12)': 'Digits in the invoice number.|6',
        'start number': 'First invoice number.|1',
        'header text': 'Text printed at the top.|Tax Invoice',
        'footer text': 'Text printed at the bottom.|Thank you for your business',
        'company logo': 'Logo printed on the invoice.|logo.png',
        'logo height': 'Logo height in pixels.|60',
        'logo width': 'Logo width in pixels.|120',
        'primary color': 'Main colour of the invoice.|#7c3aed',
        'invoice date format': 'How dates are printed.|d-m-Y',
        'field belongs to': 'Screen the custom field is added to.|Product',
        'field name': 'Label of the custom field.|Pack size',
        'field type': 'Kind of input.|Text',
        'grid (bootstrap column eq. 12) - max is 12': 'Width of the field; 12 = full row, 6 = half.|6',
        'sticker sheet setting name': 'Name of the label sheet.|A4 65 labels',
        'sticker sheet setting description': 'Notes about the label sheet.|Avery L7651',
        'additional top margin (in inches)': 'Extra space above the first row.|0.1',
        'additional left margin (in inches)': 'Extra space left of the first column.|0.1',
        'width of sticker (in inches)': 'Width of one label.|1.5',
        'height of sticker (in inches)': 'Height of one label.|0.8',
        'paper width (in inches)': 'Width of the sheet.|8.27',
        'paper height (in inches)': 'Height of the sheet.|11.69',
        'stickers in one row': 'Labels across the sheet.|5',
        'distance between two rows (in inches)': 'Gap between rows of labels.|0',
        'distance between two columns (in inches)': 'Gap between columns of labels.|0.1',
        'no of stickers per sheet': 'Labels on one sheet.|65',
    };

    // Gateway and provider credentials share one meaning, whatever the provider calls them.
    const CREDENTIAL = /^(api|app|auth|public|private|secret|consumer|client|callback)?[ _]?(key|secret|token|sid|id|serial)$|account sid|auth token|api token|terminal_serial|^(app|consumer|client)_?(key|secret|id)$/;
    const CREDENTIAL_HELP = "Copied from the provider's dashboard. Keep it secret.|pk_live_51H…";

    const key = text => text.toLowerCase().replace(/[*:₹·•]/g, ' ').replace(/\[\+\]/g, ' ').replace(/\bno\./g, 'no')
        .replace(/\(\s*(cgst\+sgst or igst|sets bill due date|0 = none|you owe|optional)?\s*\)/g, ' ')
        .replace(/\s+/g, ' ').trim().replace(/\.$/, '');

    let tip = null;

    function hide() { if (tip) tip.hidden = true; }

    function show(icon) {
        if (!tip) {
            tip = document.createElement('div');
            tip.className = 'field-help-tip';
            tip.setAttribute('role', 'tooltip');
            tip.id = 'field-help-tip';
            document.body.appendChild(tip);
        }
        const [text, example] = icon.dataset.helpText.split('|');
        tip.replaceChildren(document.createTextNode(text.trim()));
        if (example) {
            const eg = document.createElement('div');
            eg.className = 'field-help-eg';
            eg.textContent = 'e.g. ' + example.trim();
            tip.appendChild(eg);
        }
        tip.hidden = false;
        const box = icon.getBoundingClientRect();
        const left = Math.max(8, Math.min(box.left - 8, window.innerWidth - tip.offsetWidth - 8));
        const below = box.bottom + 6 + tip.offsetHeight < window.innerHeight;
        tip.style.left = left + 'px';
        tip.style.top = (below ? box.bottom + 6 : box.top - tip.offsetHeight - 6) + 'px';
        icon.setAttribute('aria-describedby', tip.id);
    }

    // A label belongs to a form field when it names one with for=, wraps one, or sits right before one.
    function labelsField(label) {
        if (label.htmlFor) return !!document.getElementById(label.htmlFor);
        if (label.querySelector('input, select, textarea')) return true;
        const next = label.nextElementSibling;
        const field = 'input, select, textarea, button, [role=group], .bootstrap-select, .input-group, .form-control, .party-info-compact-inline, .terms-compact-inline';
        return !!next && (next.matches(field) || !!next.querySelector(field));
    }

    const requiredText = new WeakMap();
    function syncRequiredMarkers(root) {
        const controls = 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]), select, textarea';
        root.querySelectorAll('label').forEach(label => {
            let field = label.control?.matches(controls) ? label.control : label.querySelector(controls);
            if (!field) {
                const next = label.nextElementSibling;
                field = next?.matches(controls) ? next : next?.querySelector(controls);
            }
            if (!field) return;
            const required = !field.disabled && (field.required || field.getAttribute('aria-required') === 'true');
            const walker = document.createTreeWalker(label, NodeFilter.SHOW_TEXT);
            while (walker.nextNode()) {
                const node = walker.currentNode;
                if (node.parentElement.closest('.field-help, input, select, textarea, button')) continue;
                if (!requiredText.has(node) && node.textContent.includes('*')) requiredText.set(node, node.textContent);
                if (!requiredText.has(node)) continue;
                const original = requiredText.get(node), text = required ? original : original.replace(/\s*\*(?=\s*[:：]?\s*$)/g, '');
                if (node.textContent !== text) node.textContent = text;
            }
        });
    }

    function attach(root) {
        syncRequiredMarkers(root || document);
        (root || document).querySelectorAll('label:not([data-help-ready])').forEach(label => {
            label.setAttribute('data-help-ready', '');
            let help = label.dataset.help;
            if (!help) {
                if (label.closest('.dataTables_wrapper, nav, .side-navbar, .dropdown-menu, table, [data-no-help]') || !labelsField(label)) return;
                // The label's own words: wrapped fields, badges and side hints ("turns on GST billing") are not part of the name.
                const copy = label.cloneNode(true);
                copy.querySelectorAll('input, select, textarea, .bootstrap-select, .badge, .text-muted, small, kbd, .cp-opt').forEach(node => node.remove());
                const own = key(copy.textContent);
                help = GLOSSARY[own] || (CREDENTIAL.test(own) ? CREDENTIAL_HELP : null);
                if (!help) return;
            }
            const icon = document.createElement('span');
            icon.className = 'field-help';
            icon.textContent = 'i';
            icon.tabIndex = -1; // Tab flow stays field-to-field; hover or click shows it.
            icon.setAttribute('aria-label', 'Help: ' + help.replace('|', ' e.g. '));
            icon.dataset.helpText = help;
            icon.addEventListener('mouseenter', () => show(icon));
            icon.addEventListener('mouseleave', hide);
            icon.addEventListener('click', event => { event.preventDefault(); event.stopPropagation(); tip && !tip.hidden ? hide() : show(icon); });
            // Next to the words, not after a field the label wraps: <label><span>GSTIN</span><input></label>.
            const field = label.querySelector('input, select, textarea');
            let words = field && field.parentNode === label ? field.previousSibling : null;
            while (words && words.nodeType === Node.TEXT_NODE && !words.textContent.trim()) words = words.previousSibling;
            if (!words) label.appendChild(icon); // no wrapped field, or it comes first (a checkbox)
            else if (words.nodeType === 1 && !words.matches('br, img, input, select, textarea, button')) words.appendChild(icon);
            else { // bare words: keep them and the icon on one line even when the label stacks its children
                const line = document.createElement('span');
                label.insertBefore(line, field);
                line.append(...Array.from(label.childNodes).slice(0, Array.from(label.childNodes).indexOf(line)), icon);
            }
        });
    }

    document.addEventListener('scroll', hide, true);
    document.addEventListener('keydown', event => { if (event.key === 'Escape') hide(); });
    window.zoloFieldHelp = attach;
    const start = () => {
        attach();
        // Fields added later (modals, injected GST fields, ajax forms) get their help too.
        let pending = null;
        // Ignore table redraws, status text and option lists that cannot change a field label.
        const relevant = 'label,input,select,textarea';
        new MutationObserver(records => {
            if (pending) return;
            const changed = records.some(record => record.type === 'attributes' ||
                Array.from(record.addedNodes).some(node => node.nodeType === 1 &&
                    (node.matches(relevant) || node.querySelector(relevant))));
            if (changed) pending = setTimeout(() => { pending = null; attach(); }, 250);
        })
            .observe(document.body, {childList: true, subtree: true, attributes: true, attributeFilter: ['required', 'disabled', 'aria-required']});
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
